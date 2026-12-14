<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Enums\Role;
use App\Libraries\Audit;
use App\Libraries\KnownDevice;
use App\Libraries\NotificationPrefs;
use App\Libraries\PasswordFailures;
use App\Libraries\SecurityNotice;
use App\Libraries\Settings;
use App\Libraries\StepUp;
use App\Libraries\Totp;
use CodeIgniter\HTTP\RedirectResponse;

class AccountController extends BaseController
{
    /**
     * Sign-in state these pages work with. $this->me carries profile columns
     * only (it reaches every view), so the password hash, the 2FA secret and
     * recovery codes are read here, for this one account, when needed.
     */
    private const ACCOUNT_COLUMNS = 'id, password_hash, totp_secret, totp_last_step, totp_recovery, totp_enabled_at, auth_provider, must_change_password, notify_digest';

    /**
     * @var array<string, mixed>|null
     */
    private ?array $account = null;

    /**
     * The signed-in account's credential and sign-in columns (ACCOUNT_COLUMNS),
     * read once per request.
     *
     * @return array<string, mixed>
     */
    private function account(): array
    {
        return $this->account ??= $this->db->table('users')->select(self::ACCOUNT_COLUMNS)
            ->where('id', (int) $this->me['id'])->get()->getRowArray() ?? [];
    }

    private function twoFactorOn(): bool
    {
        return ! empty($this->account()['totp_enabled_at']);
    }

    /**
     * Forced first-run password change (see App\Filters\MustChangePassword).
     */
    public function newPassword(): RedirectResponse|string
    {
        if (! $this->me) {
            return redirect()->to('/login');
        }
        if (! (int) $this->account()['must_change_password']) {
            return redirect()->to($this->isAgentRole() ? '/app/dashboard' : '/portal');
        }

        return view('auth/new_password', ['me' => $this->me]);
    }

    public function password(): RedirectResponse
    {
        $current = (string) $this->request->getPost('current');
        $new     = (string) $this->request->getPost('password');
        $confirm = (string) $this->request->getPost('confirm');

        // The same per-account failure cap as sign-in (shared counter), so a
        // stolen session cannot guess the current password without limit.
        // A browser known for the account has a cap of its own (KnownDevice).
        $device = KnownDevice::token($this->request, $this->me['email']);
        if (! PasswordFailures::reserve($this->me['email'], $device)) {
            Audit::log('password.change_paused', $this->me['email']);
            $this->toast(self::passwordPausedMessage(), 'warn');

            return redirect()->back();
        }
        if (! password_verify($current, (string) $this->account()['password_hash'])) {
            $this->toast(lang('Account.toast.wrongCurrent'), 'warn'); // counted by reserve()

            return redirect()->back();
        }
        // The current password was right: this attempt is not a failure.
        PasswordFailures::clear($this->me['email'], $device);
        if ($problem = self::passwordProblem($new, $this->me['email'])) {
            $this->toast($problem, 'warn');
        } elseif ($new !== $confirm) {
            $this->toast(lang('Account.toast.mismatch'), 'warn');
        } else {
            $this->db->table('users')->where('id', $this->me['id'])->update([
                'password_hash'        => password_hash($new, PASSWORD_DEFAULT),
                'must_change_password' => 0,
            ]);
            // A password change must evict remembered devices and stale sessions,
            // and any reset link still in someone's inbox.
            $this->invalidateOtherSessions();
            $this->bumpSessionEpoch();
            $this->db->table('password_resets')->where('email', $this->me['email'])->delete();
            Audit::log('password.changed', $this->me['email']);
            SecurityNotice::send((string) $this->me['email'], (string) $this->me['name'], SecurityNotice::PASSWORD_CHANGED);
            $this->toast(lang('Account.toast.passwordChanged'));

            return redirect()->to($this->isAgentRole() ? '/app/dashboard' : '/portal');
        }

        return redirect()->back();
    }

    /**
     * Shown when the account's password-failure cap (see PasswordFailures) is reached.
     */
    public static function passwordPausedMessage(): string
    {
        return lang('Account.toast.paused', [PasswordFailures::lockMinutes()]);
    }

    // ---------- shared bits for the account pages ----------

    /**
     * Account pages render inside whichever shell the person normally uses:
     * the agent workspace for agent roles, the help portal for requesters.
     */
    private function accountShared(string $title): array
    {
        if ($this->isAgentRole()) {
            return $this->agentShared() + ['layout' => 'layouts/agent', 'title' => $title, 'nav' => 'account'];
        }
        $open = $this->db->table('tickets')->where('requester_id', $this->me['id'])->whereIn('status', TH_OPEN_STATES)->countAllResults();

        return ['me' => $this->me, 'portalOpenCount' => $open, 'users' => $this->users(), 'layout' => 'layouts/portal', 'title' => $title, 'pnav' => 'account'];
    }

    /**
     * Is this account in scope of the admin's "2FA required" policy?
     */
    public static function mfaRequiredFor(array $user): bool
    {
        $policy = Settings::get('mfa_required_roles', 'none');
        if ($policy === 'all') {
            return true;
        }
        if ($policy === 'agents') {
            return Role::isStaff($user['role'] ?? '');
        }

        return false;
    }

    // ---------- two-factor authentication ----------

    public function security(): string
    {
        $account  = $this->account();
        $enabled  = ! empty($account['totp_enabled_at']);
        $pending  = $enabled ? null : (string) $this->session->get('totp_pending_secret');
        $recovery = json_decode((string) ($account['totp_recovery'] ?? '[]'), true) ?: [];

        return view('account/security', $this->accountShared(lang('Account.security.title')) + [
            'totpEnabled'   => $enabled,
            'totpEnabledAt' => $account['totp_enabled_at'] ?? null,
            'pendingSecret' => $pending,
            'pendingUri'    => $pending ? Totp::uri($pending, $this->me['email']) : null,
            'recoveryLeft'  => count($recovery),
            'newCodes'      => $this->session->getFlashdata('recovery_codes'),
            'mfaRequired'   => self::mfaRequiredFor($this->me),
            'localPassword' => $this->hasLocalPassword(),
            'authProvider'  => $account['auth_provider'] ?? null,
        ]);
    }

    /**
     * SSO/LDAP accounts hold a random password nobody knows; confirm those with a TOTP code instead.
     */
    private function hasLocalPassword(): bool
    {
        return in_array($this->account()['auth_provider'] ?? 'local', ['local', '', null], true);
    }

    /**
     * Step 1: mint a secret and show the QR. Nothing is saved until a code verifies.
     */
    public function securityEnrol(): RedirectResponse
    {
        if ($this->twoFactorOn()) {
            $this->toast(lang('Account.toast.alreadyOn'), 'warn');

            return redirect()->to('/account/security');
        }
        $this->session->set('totp_pending_secret', Totp::generateSecret());

        return redirect()->to('/account/security');
    }

    /**
     * Step 2: a correct code from the app proves the secret was captured; enable it.
     */
    public function securityEnable(): RedirectResponse
    {
        $secret = (string) $this->session->get('totp_pending_secret');
        if ($secret === '' || $this->twoFactorOn()) {
            return redirect()->to('/account/security');
        }
        if (service('throttler')->check('totp_enable_' . $this->me['id'], 10, MINUTE) === false) {
            $this->toast(lang('Account.toast.waitMinute'), 'warn');

            return redirect()->to('/account/security');
        }
        // Turning two-factor on binds the account to an authenticator: a
        // hijacked session must not be able to bind it to the attacker's and
        // lock the owner out. The password, or (for directory and SSO
        // accounts, which have none here) a sign-in within StepUp::WINDOW.
        if ($this->hasLocalPassword() ? ! $this->confirmIdentity() : ! StepUp::recent()) {
            if (! $this->hasLocalPassword()) {
                $this->toast(lang('Account.confirm.signInAgain'), 'warn');
            }

            return redirect()->to('/account/security');
        }
        if (! Totp::verify($secret, (string) $this->request->getPost('code'))) {
            $this->toast(lang('Account.toast.codeMismatch'), 'warn');

            return redirect()->to('/account/security');
        }
        $codes = Totp::generateRecoveryCodes();
        $this->db->table('users')->where('id', $this->me['id'])->update([
            'totp_secret'     => Totp::encryptSecret($secret),
            'totp_enabled_at' => date('Y-m-d H:i:s'),
            'totp_recovery'   => json_encode(Totp::hashRecovery($codes)),
        ]);
        $this->session->remove('totp_pending_secret');
        // Other sessions and remembered devices were trusted before 2FA existed;
        // make them sign in again (with a code). Someone who knew the password
        // and is already signed in elsewhere is exactly who this should shut out.
        $this->invalidateOtherSessions();
        $this->bumpSessionEpoch();
        $this->session->setFlashdata('recovery_codes', $codes);
        Audit::log('2fa.enabled', $this->me['email']);
        SecurityNotice::send((string) $this->me['email'], (string) $this->me['name'], SecurityNotice::MFA_ENABLED);
        $this->toast(lang('Account.toast.mfaOn'));

        return redirect()->to('/account/security');
    }

    public function securityRecovery(): RedirectResponse
    {
        if (! $this->twoFactorOn()) {
            return redirect()->to('/account/security');
        }
        if (! $this->confirmIdentity()) {
            return redirect()->to('/account/security');
        }
        $codes = Totp::generateRecoveryCodes();
        $this->db->table('users')->where('id', $this->me['id'])->update(['totp_recovery' => json_encode(Totp::hashRecovery($codes))]);
        $this->session->setFlashdata('recovery_codes', $codes);
        Audit::log('2fa.recovery_regenerated', $this->me['email']);
        SecurityNotice::send((string) $this->me['email'], (string) $this->me['name'], SecurityNotice::RECOVERY_CODES);
        $this->toast(lang('Account.toast.codesRegenerated'));

        return redirect()->to('/account/security');
    }

    /**
     * GET account/confirm: prove it is you before a sensitive change (StepUp).
     */
    public function confirm(): string
    {
        return view('account/confirm', $this->accountShared(lang('Account.confirm.title')) + ['method' => $this->confirmMethod()]);
    }

    /**
     * POST account/confirm: on success, back to the page that asked.
     */
    public function confirmSubmit(): RedirectResponse
    {
        if ($this->confirmMethod() === 'none' || ! $this->confirmIdentity()) {
            return redirect()->to('/account/confirm');
        }
        $back = (string) $this->session->get('stepup_return');
        $this->session->remove('stepup_return');
        $this->toast(lang('Account.confirm.done'));

        // A path on this site: "/x", never "//host" or "/\host".
        return redirect()->to(preg_match('~^/(?![/\\\\])~', $back) ? $back : '/');
    }

    /**
     * How this account confirms it is them: its password, else a code from
     * its authenticator, else only by signing in again ('none').
     */
    private function confirmMethod(): string
    {
        if ($this->hasLocalPassword()) {
            return 'password';
        }

        return ! empty($this->account()['totp_secret']) && $this->twoFactorOn() ? 'code' : 'none';
    }

    public function securityDisable(): RedirectResponse
    {
        if (! $this->twoFactorOn()) {
            return redirect()->to('/account/security');
        }
        if (! $this->confirmIdentity()) {
            return redirect()->to('/account/security');
        }
        $this->db->table('users')->where('id', $this->me['id'])->update([
            'totp_secret' => null, 'totp_enabled_at' => null, 'totp_recovery' => null,
        ]);
        Audit::log('2fa.disabled', $this->me['email']);
        SecurityNotice::send((string) $this->me['email'], (string) $this->me['name'], SecurityNotice::MFA_DISABLED);
        $this->toast(self::mfaRequiredFor($this->me)
            ? lang('Account.toast.mfaOffRequired')
            : lang('Account.toast.mfaOff'), self::mfaRequiredFor($this->me) ? 'warn' : 'ok');

        return redirect()->to('/account/security');
    }

    /**
     * Re-authenticate before a sensitive 2FA change: the current password for
     * local accounts, a current TOTP code for accounts signed in via SSO/LDAP.
     */
    private function confirmIdentity(): bool
    {
        if (service('throttler')->check('2fa_confirm_' . $this->me['id'], 5, MINUTE) === false) {
            $this->toast(lang('Account.toast.waitMinute'), 'warn');

            return false;
        }
        if ($this->hasLocalPassword()) {
            $device = KnownDevice::token($this->request, $this->me['email']);
            if (! PasswordFailures::reserve($this->me['email'], $device)) {
                Audit::log('2fa.confirm_paused', $this->me['email']);
                $this->toast(self::passwordPausedMessage(), 'warn');

                return false;
            }
            if (password_verify((string) $this->request->getPost('password'), (string) $this->account()['password_hash'])) {
                PasswordFailures::clear($this->me['email'], $device);
                StepUp::mark();

                return true;
            }
            $this->toast(lang('Account.toast.wrongPassword'), 'warn'); // counted by reserve()

            return false;
        }
        // A code works once (as at sign-in): one seen over a shoulder or in a
        // log cannot be replayed to turn two-factor off.
        if (! empty($this->account()['totp_secret']) && Totp::verifyOnce($this->account(), (string) $this->request->getPost('code'))) {
            StepUp::mark();

            return true;
        }
        $this->toast(lang('Account.toast.enterCode'), 'warn');

        return false;
    }

    // ---------- notification preferences ----------

    public function notifications(): string
    {
        return view('account/notifications', $this->accountShared(lang('Account.notif.title')) + [
            'triggers' => NotificationPrefs::triggers(),
            'prefs'    => NotificationPrefs::load((int) $this->me['id']),
            'digest'   => (bool) ($this->account()['notify_digest'] ?? 0),
            'digestOn' => true,
        ]);
    }

    public function saveNotifications(): RedirectResponse
    {
        $posted = (array) ($this->request->getPost('pref') ?? []);
        $prefs  = [];

        foreach (array_keys(NotificationPrefs::triggers()) as $trigger) {
            $prefs[$trigger] = [
                'email'  => ! empty($posted[$trigger]['email']),
                'in_app' => ! empty($posted[$trigger]['in_app']),
            ];
        }
        NotificationPrefs::save((int) $this->me['id'], $prefs, (bool) $this->request->getPost('digest'));
        Audit::log('notifications.prefs_saved', $this->me['email']);
        $this->toast(lang('Account.toast.prefsSaved'));

        return redirect()->to('/account/notifications');
    }

    /**
     * Sign out every other session for this account (see App\Filters\SessionEpoch)
     * while keeping this one: the new epoch is written into the current session.
     */
    private function bumpSessionEpoch(): void
    {
        $this->db->table('users')->where('id', $this->me['id'])->set('session_epoch', 'session_epoch + 1', false)->update();
        $row = $this->db->table('users')->select('session_epoch')->where('id', $this->me['id'])->get()->getRowArray();
        $this->session->set('session_epoch', (int) ($row['session_epoch'] ?? 0));
    }
}
