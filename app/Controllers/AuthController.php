<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Enums\Role;
use App\Libraries\Audit;
use App\Libraries\Branding;
use App\Libraries\KnownDevice;
use App\Libraries\Ldap;
use App\Libraries\Oidc;
use App\Libraries\PasswordFailures;
use App\Libraries\Saml;
use App\Libraries\SecurityNotice;
use App\Libraries\Settings;
use App\Libraries\SsoErrors;
use App\Libraries\Totp;
use App\Libraries\Users;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Exception;
use OneLogin\Saml2\Error as SamlError;
use RuntimeException;

class AuthController extends BaseController
{
    // ---------- Microsoft Entra ID (Azure AD) SSO ----------

    /**
     * A bcrypt hash of a random string, used so a login attempt against an
     * unknown email costs the same as one against a real account. Without it
     * the response time reveals which emails exist.
     */
    private const DUMMY_HASH = '$2y$10$u8XEVazbiqADTLzbsqloiu7ioInWHMpb45SzZbky2LoF/95rYTr5i';

    /**
     * Pays for one bcrypt verify against a throwaway hash and always fails, so
     * an unknown email takes as long as a wrong password.
     */
    private static function dummyVerify(string $password): bool
    {
        // @phpstan-ignore function.resultUnused (the time it takes is the point)
        password_verify($password, self::DUMMY_HASH);

        return false;
    }

    public function index(): RedirectResponse
    {
        if ($this->me) {
            // withCookies(): see login().
            return redirect()->to($this->isAgentRole() ? '/app/dashboard' : '/portal')->withCookies();
        }

        return redirect()->to('/login');
    }

    public function login(): RedirectResponse|string
    {
        if ($this->me) {
            // withCookies(): a remembered-device sign-in has just rotated the
            // th_remember cookie on the controller response; a RedirectResponse
            // does not carry it otherwise, and the browser would keep the old,
            // now useless, one.
            return redirect()->to($this->isAgentRole() ? '/app/dashboard' : '/portal')->withCookies();
        }

        $error = $this->session->getFlashdata('error');
        if (! $error && $this->request->getGet('signed_out')) {
            $error = 'Your password was changed, so this device was signed out. Sign in again.';
        }

        return view('auth/login', [
            'error'        => $error,
            'azureEnabled' => Settings::get('azure_enabled') === '1' && Settings::get('azure_client_id') !== '',
            'oidcEnabled'  => Oidc::enabled(),
            'oidcLabel'    => Oidc::buttonLabel(),
            'ldapEnabled'  => Ldap::enabled(),
            'samlEnabled'  => Saml::enabled(),
            'samlLabel'    => Saml::buttonLabel(),
        ]);
    }

    /**
     * The tenant segment of the Microsoft login URL: a directory GUID only.
     * The multi-tenant aliases ("common" / "organizations") are refused on
     * purpose — with them anyone can create their own Entra tenant, set a
     * user's mail attribute to one of ours and be issued a valid token for it
     * (the "nOAuth" account-takeover pattern). A GUID lets azureCallback() pin
     * every token to this one directory.
     */
    private function azureTenant(): ?string
    {
        $tenant = strtolower(trim(Settings::get('azure_tenant_id')));

        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $tenant) ? $tenant : null;
    }

    /**
     * Map the id_token `groups` claim onto a TicketHub role. Only active when an
     * admin has set at least one group id; then membership decides Administrator
     * > Agent > Requester. Returns null when the claim cannot be trusted (not
     * configured, or Entra omitted it because the user is in too many groups).
     */
    private function roleFromGroups(array $claims): ?string
    {
        $adminGroup = strtolower(trim(Settings::get('sso_admin_group')));
        $agentGroup = strtolower(trim(Settings::get('sso_agent_group')));
        if ($adminGroup === '' && $agentGroup === '') {
            return null;
        }
        if (! isset($claims['groups']) || ! is_array($claims['groups'])) {
            // "hasgroups"/"_claim_names" means overage: the list must be fetched from Graph, which we do not do.
            log_message('warning', 'Azure SSO: role mapping configured but the id_token carried no groups claim (overage or claim not enabled).');

            return null;
        }
        $groups = array_map('strtolower', array_map('strval', $claims['groups']));
        if ($adminGroup !== '' && in_array($adminGroup, $groups, true)) {
            return Role::Administrator->value;
        }
        if ($agentGroup !== '' && in_array($agentGroup, $groups, true)) {
            return Role::Agent->value;
        }

        return Role::Requester->value;
    }

    public function azure(): RedirectResponse
    {
        $tenant = $this->azureTenant();
        if (Settings::get('azure_enabled') !== '1' || Settings::get('azure_client_id') === '' || $tenant === null) {
            $this->session->setFlashdata('error', 'Microsoft sign-in is not enabled or not fully configured.');

            return redirect()->to('/login');
        }
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $this->session->set(['azure_state' => $state, 'azure_nonce' => $nonce]);

        $params = http_build_query([
            'client_id'     => Settings::get('azure_client_id'),
            'response_type' => 'code',
            'redirect_uri'  => site_url('auth/azure/callback'),
            'response_mode' => 'query',
            'scope'         => 'openid profile email User.Read',
            'state'         => $state,
            'nonce'         => $nonce,
        ]);

        return redirect()->to('https://login.microsoftonline.com/' . $tenant . '/oauth2/v2.0/authorize?' . $params);
    }

    /**
     * Decode a JWT payload without verifying (transport trust is established below).
     */
    private function jwtPayload(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return [];
        }
        $json = base64_decode(strtr($parts[1], '-_', '+/'), true);

        return $json ? (json_decode($json, true) ?: []) : [];
    }

    public function azureCallback(): RedirectResponse
    {
        $state = (string) $this->request->getGet('state');
        $code  = (string) $this->request->getGet('code');
        $saved = (string) $this->session->get('azure_state');
        $this->session->remove('azure_state');

        if (($err = $this->request->getGet('error')) !== null && $err !== '') {
            // Anyone can put these parameters in a link: show a fixed sentence, log the raw values.
            $this->logIdpError('Azure SSO', $err);
            $this->session->setFlashdata('error', SsoErrors::message('Microsoft sign-in', is_string($err) ? $err : ''));

            return redirect()->to('/login');
        }
        if ($code === '' || $saved === '' || ! hash_equals($saved, $state)) {
            $this->session->setFlashdata('error', 'Microsoft sign-in failed: invalid state. Please try again.');

            return redirect()->to('/login');
        }

        $tenant = $this->azureTenant();
        if ($tenant === null) {
            $this->session->setFlashdata('error', 'Microsoft sign-in is not fully configured.');

            return redirect()->to('/login');
        }
        $client = service('curlrequest', ['timeout' => 10, 'http_errors' => false]);

        try {
            $res = $client->post('https://login.microsoftonline.com/' . $tenant . '/oauth2/v2.0/token', [
                'form_params' => [
                    'client_id'     => Settings::get('azure_client_id'),
                    'client_secret' => Settings::get('azure_client_secret'),
                    'grant_type'    => 'authorization_code',
                    'code'          => $code,
                    'redirect_uri'  => site_url('auth/azure/callback'),
                    'scope'         => 'openid profile email User.Read',
                ],
            ]);
            $token = json_decode((string) $res->getBody(), true) ?: [];
            if (empty($token['access_token'])) {
                // Log the error code only — descriptions disclose tenant/app details.
                log_message('error', 'Azure SSO token error: {err}', ['err' => (string) ($token['error'] ?? 'unknown')]);
                $this->session->setFlashdata('error', 'Microsoft sign-in failed. Contact an administrator if this continues.');

                return redirect()->to('/login');
            }

            /*
             * Pin the identity to the configured tenant. Without this, anyone can
             * spin up their own Entra tenant, set a user's mail attribute to one of
             * ours and be issued a valid token for it (the "nOAuth" pattern).
             * The id_token comes straight from Microsoft's token endpoint over TLS
             * in this back-channel exchange, so its claims are trustworthy here.
             */
            $claims = $this->jwtPayload((string) ($token['id_token'] ?? ''));
            $nonce  = (string) $this->session->get('azure_nonce');
            $this->session->remove('azure_nonce');

            if (! $claims
                || ! hash_equals(strtolower($tenant), strtolower((string) ($claims['tid'] ?? '')))
                || ! hash_equals(Settings::get('azure_client_id'), (string) ($claims['aud'] ?? ''))
                || ($nonce !== '' && ! hash_equals($nonce, (string) ($claims['nonce'] ?? '')))
                || (int) ($claims['exp'] ?? 0) < time()) {
                log_message('error', 'Azure SSO rejected: identity token failed tenant/audience/nonce validation.');
                $this->session->setFlashdata('error', 'Microsoft sign-in failed: that account is not part of this organisation.');

                return redirect()->to('/login');
            }
            $azureOid = (string) ($claims['oid'] ?? '');

            $meRes = $client->get('https://graph.microsoft.com/v1.0/me', [
                'headers' => ['Authorization' => 'Bearer ' . $token['access_token']],
            ]);
            $profile = json_decode((string) $meRes->getBody(), true) ?: [];
        } catch (HTTPException $e) {
            log_message('error', 'Azure SSO exception: {msg}', ['msg' => $e->getMessage()]);
            $this->session->setFlashdata('error', 'Microsoft sign-in failed: could not reach Microsoft. Check the network and try again.');

            return redirect()->to('/login');
        }

        $email = strtolower((string) ($profile['mail'] ?? $profile['userPrincipalName'] ?? ''));
        $name  = (string) ($profile['displayName'] ?? $email);
        if ($email === '') {
            $this->session->setFlashdata('error', 'Microsoft sign-in failed: your account has no email address we can match.');

            return redirect()->to('/login');
        }

        // Matched on the immutable directory object id first (an email can be
        // renamed), bound on first sign-in; see Users::provision().
        // Entra-specific, on purpose: no domain list (the tenant is pinned
        // above) and creating accounts is opt-in (azure_autoprovision).
        $result = Users::provision(
            'azure',
            $email,
            $name,
            subject: $azureOid,
            mappedRole: $this->roleFromGroups($claims),
            mayCreate: Settings::get('azure_autoprovision') === '1',
        );

        return $this->signInProvisioned($result, 'azure', [
            Users::REFUSED_CONFLICT   => 'Microsoft sign-in failed: that email conflicts with an existing account. Contact an administrator.',
            Users::REFUSED_REBIND     => 'Microsoft sign-in failed: this account is linked to a different Microsoft identity. Contact an administrator.',
            Users::REFUSED_CREATE_OFF => 'Microsoft sign-in failed: no matching account. Ask an administrator to invite you.',
            Users::REFUSED_INVALID    => 'Microsoft sign-in failed: your account has no email address we can match.',
        ]);
    }

    /**
     * The end of every external sign-in: refuse with the provider's wording
     * when Users::provision() said no, refuse deactivated accounts, otherwise
     * continue to beginLogin(). The local-administrator refusal reads the
     * same for every provider.
     *
     * @param array{user: ?array, refused: ?string, error: string} $result
     * @param array<string, string>                                $messages refusal reason => flash message
     */
    private function signInProvisioned(array $result, string $provider, array $messages): RedirectResponse
    {
        $messages += [
            Users::REFUSED_ADMIN_LINK => 'That email belongs to a local administrator account. Sign in with its email and password instead.',
        ];
        $user = $result['user'];
        if ($user === null) {
            $this->session->setFlashdata('error', $messages[$result['refused']] ?? 'Sign-in failed. Contact an administrator if this continues.');

            return redirect()->to('/login');
        }
        if (! (int) $user['active']) {
            $this->session->setFlashdata('error', 'This account has been deactivated. Contact an administrator.');

            return redirect()->to('/login');
        }

        return $this->beginLogin($user, false, $provider);
    }

    public function attempt(): RedirectResponse
    {
        $email    = Users::normalize((string) $this->request->getPost('email'));
        $password = (string) $this->request->getPost('password');

        // Throttles: 5 attempts per minute per IP+email, 20 per 15 minutes per IP
        // (password spraying across accounts), and — independent of IP — a cap on
        // failed passwords per account (PasswordFailures, shared with the
        // "current password" checks). A browser that has signed in to this
        // account before has a cap of its own, so a stranger who pauses the
        // account does not lock its owner out (KnownDevice).
        $throttler  = service('throttler');
        $ip         = $this->request->getIPAddress();
        $perAccount = $throttler->check('login_' . md5($ip . '|' . $email), 5, MINUTE);
        $perIp      = $throttler->check('loginip_' . md5($ip), 20, 15 * MINUTE);
        if ($perAccount === false || $perIp === false) {
            Audit::log('login.throttled', $email);
            $this->session->setFlashdata('error', 'Too many attempts. Wait a few minutes, then try again.');

            return redirect()->to('/login');
        }

        $device = KnownDevice::token($this->request, $email);
        // Counts this attempt now (cleared below on a right password).
        if (! PasswordFailures::reserve($email, $device)) {
            Audit::log($device === null ? 'login.account_paused' : 'login.device_paused', $email);
            $this->session->setFlashdata('error', 'Too many attempts. Wait a few minutes, then try again.');

            return redirect()->to('/login');
        }

        $user = Users::byEmail($email);

        // Directory accounts: when LDAP is on and this is not a local account,
        // the directory decides. Local users keep their local password.
        $provider      = 'local';
        $directoryOwns = Ldap::enabled() && $user && ($user['auth_provider'] ?? '') === 'ldap';
        if (Ldap::enabled() && (! $user || ($user['auth_provider'] ?? '') === 'ldap')) {
            try {
                $entry = Ldap::authenticate($email, $password);
            } catch (RuntimeException $e) {
                // Ldap throws only for infrastructure problems (no extension, host down, service bind failed).
                log_message('error', 'LDAP login error: {msg}', ['msg' => $e->getMessage()]);
                Audit::log('login.failed', $email . ' (directory unreachable)');
                $this->session->setFlashdata('error', 'The directory could not be reached. Try again shortly or contact an administrator.');

                return redirect()->to('/login');
            }
            if ($entry) {
                $user = $this->provisionDirectoryUser($user, $entry, $email);
                if ($user === null) {
                    return redirect()->to('/login');
                }
                $provider = 'ldap';
            }
        }

        // Constant-time-ish: unknown emails still pay for one bcrypt verify.
        $ok = $provider === 'ldap' || ($user
            ? password_verify($password, $user['password_hash'])
            : self::dummyVerify($password));
        // A directory-owned account whose directory bind just failed does not
        // get a second chance on a local password: the directory decides, so
        // someone disabled in AD stays out even if a local hash exists.
        if ($directoryOwns && $provider !== 'ldap') {
            $ok = false;
        }

        // SSO-required accounts get the same answer whether or not the password
        // was right, so this message never confirms a guessed password.
        // With an SSO policy on, every failure shows the same combined message, so
        // the answer never reveals which addresses belong to SSO-only (staff) roles.
        $failMessage = Settings::get('sso_required_roles', 'none') === 'none'
            ? 'That email and password combination does not match.'
            : 'That email and password combination does not match. If your role signs in with single sign-on, use one of the buttons below instead.';
        if ($user && $provider === 'local' && (int) $user['active'] && $this->localLoginBlocked($user)) {
            Audit::log('login.sso_required', $email);
            $this->session->setFlashdata('error', $failMessage);

            return redirect()->to('/login');
        }
        if (! $ok) {
            Audit::log('login.failed', $email); // already counted by reserve()
            $this->session->setFlashdata('error', $failMessage);

            return redirect()->to('/login');
        }
        PasswordFailures::clear($email, $device);
        if (! (int) $user['active']) {
            $this->session->setFlashdata('error', 'This account has been deactivated. Contact an administrator.');

            return redirect()->to('/login');
        }

        // Migrate the stored hash if the cost/algorithm default has moved on.
        if ($provider === 'local' && password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $this->db->table('users')->where('id', $user['id'])->update([
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ]);
        }

        return $this->beginLogin($user, (bool) $this->request->getPost('remember'), $provider);
    }

    /**
     * The `sso_required_roles` policy (none | agents | all): true when this
     * account must not be let in on a plain local password, even a correct
     * one. Administrators are always exempt — a misconfigured or unreachable
     * identity provider must never be able to lock every admin out of their
     * own instance with no way back in. LDAP accounts are unaffected by
     * this check entirely (attempt() only calls it for $provider === 'local').
     */
    private function localLoginBlocked(array $user): bool
    {
        return Users::localPasswordBlocked($user);
    }

    // ---------- shared login completion + two-factor ----------

    /**
     * Credentials have been verified. Either finish the login, or — when the
     * account has TOTP enabled — park it in the session and ask for a code.
     */
    private function beginLogin(array $user, bool $remember, string $provider): RedirectResponse
    {
        if (! empty($user['totp_enabled_at'])) {
            $this->session->regenerate();
            $this->session->set([
                'pending_2fa' => [
                    'user_id'  => (int) $user['id'],
                    'remember' => $remember,
                    'provider' => $provider,
                    'at'       => time(),
                ],
            ]);

            return redirect()->to('/login/2fa');
        }

        return $this->finishLogin($user, $remember, $provider);
    }

    /**
     * The one place a session is minted: session_epoch, remember cookie, audit, landing page.
     */
    private function finishLogin(array $user, bool $remember, string $provider): RedirectResponse
    {
        $this->session->regenerate();
        $this->session->remove('pending_2fa');
        $this->session->set([
            'user_id'       => (int) $user['id'],
            'role'          => $user['role'],
            'name'          => $user['name'],
            'session_epoch' => (int) ($user['session_epoch'] ?? 0),
            // The absolute session lifetime (SessionEpoch) and the last time
            // the person proved who they are (StepUp) both start now.
            'login_at' => time(), 'auth_at' => time(),
        ]);
        // Before the cookie: its lifetime depends on how the account signs in.
        if (($user['auth_provider'] ?? null) !== $provider) {
            $this->db->table('users')->where('id', $user['id'])->update(['auth_provider' => $provider]);
        }
        if ($remember) {
            $this->issueRememberCookie((int) $user['id']);
        }
        KnownDevice::remember($this->request, $this->response, (string) $user['email']);
        Audit::log('login.success', $user['email'] . ' via ' . $provider, (int) $user['id']);

        $agent = Role::isStaff($user['role']);
        $this->toast(lang('Auth.toast.welcome', [explode(' ', $user['name'])[0]]));

        // withCookies(): a RedirectResponse does not inherit cookies set on the
        // controller response, so the remember-me and device cookies would
        // otherwise be lost.
        return redirect()->to($agent ? '/app/dashboard' : '/portal')->withCookies();
    }

    /**
     * The user parked by beginLogin(), or null when there is none / it went stale.
     */
    private function pendingTwoFactorUser(): ?array
    {
        $p = $this->session->get('pending_2fa');
        if (! is_array($p) || empty($p['user_id']) || (int) ($p['at'] ?? 0) < time() - 10 * MINUTE) {
            $this->session->remove('pending_2fa');

            return null;
        }
        $user = $this->db->table('users')->where('id', (int) $p['user_id'])->get()->getRowArray();
        if (! $user || ! (int) $user['active'] || empty($user['totp_enabled_at'])) {
            $this->session->remove('pending_2fa');

            return null;
        }

        return $user;
    }

    public function twoFactor(): RedirectResponse|string
    {
        if ($this->me) {
            return redirect()->to($this->isAgentRole() ? '/app/dashboard' : '/portal');
        }
        if (! $this->pendingTwoFactorUser()) {
            return redirect()->to('/login');
        }

        return view('auth/two_factor', ['error' => $this->session->getFlashdata('error')]);
    }

    public function twoFactorVerify(): RedirectResponse
    {
        $user = $this->pendingTwoFactorUser();
        if (! $user) {
            $this->session->setFlashdata('error', 'Your sign-in expired. Start again.');

            return redirect()->to('/login');
        }
        $throttler = service('throttler');
        // Two buckets: per IP+account (quick feedback) and per account alone,
        // so spreading guesses over many IPs does not multiply the budget.
        // 20 per 15 minutes across all IPs keeps a 6-digit guess (3 valid
        // codes at a time) to well under 1% per day.
        if ($throttler->check('twofa_' . md5($this->request->getIPAddress() . '|' . $user['id']), 5, MINUTE) === false
            || $throttler->check('twofa_user_' . $user['id'], 20, 15 * MINUTE) === false) {
            Audit::log('login.2fa_throttled', $user['email'], (int) $user['id']);
            $this->session->setFlashdata('error', 'Too many attempts. Wait a few minutes, then try again.');

            return redirect()->to('/login/2fa');
        }

        $code = trim((string) $this->request->getPost('code'));
        $ok   = false;
        if (preg_match('/^\d{6}$/', preg_replace('/\s+/', '', $code) ?? '')) {
            // Used up on success: two requests racing with the same code cannot both succeed.
            $ok = Totp::verifyOnce($user, $code);
        } else {
            $stored = (string) ($user['totp_recovery'] ?? '[]');
            $left   = Totp::consumeRecovery(json_decode($stored, true) ?: [], $code);
            if ($left !== null) {
                // Only succeeds if nobody consumed a code between our read and
                // this write — a single recovery code can never be spent twice.
                $this->db->table('users')->where('id', $user['id'])->where('totp_recovery', $stored)
                    ->update(['totp_recovery' => json_encode($left)]);
                $ok = $this->db->affectedRows() === 1;
            }
            if ($ok) {
                Audit::log('login.2fa_recovery_used', $user['email'] . ' (' . count($left) . ' left)', (int) $user['id']);
                if (count($left) <= 2) {
                    $this->session->setFlashdata('toast', ['msg' => lang('Auth.toast.recoveryLow', [count($left)]), 'kind' => 'warn']);
                }
            }
        }
        if (! $ok) {
            Audit::log('login.2fa_failed', $user['email'], (int) $user['id']);
            $this->session->setFlashdata('error', 'That code is not right. Codes change every 30 seconds — try the current one.');

            return redirect()->to('/login/2fa');
        }
        $p = (array) $this->session->get('pending_2fa');

        return $this->finishLogin($user, ! empty($p['remember']), (string) ($p['provider'] ?? 'local'));
    }

    // ---------- LDAP / Active Directory ----------

    /**
     * Create or refresh the local account for a directory user who has just
     * authenticated. Returns the (fresh) user row, or null with a flash error
     * set when the account cannot be used.
     */
    private function provisionDirectoryUser(?array $user, array $entry, string $login): ?array
    {
        $email = $entry['email'] !== '' ? $entry['email'] : strtolower($login);
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->session->setFlashdata('error', 'Directory sign-in failed: your directory account has no email address we can use.');

            return null;
        }
        // LDAP-specific, on purpose: the directory's name, title, phone and
        // department are refreshed on every sign-in, and a linked local
        // account hands its password over to the directory (Users::provision).
        $result = Users::provision(
            'ldap',
            $email,
            $entry['name'],
            mappedRole: Ldap::roleFromGroups($entry['groups']),
            mayCreate: Settings::get('ldap_create_users', '1') === '1',
            profile: array_filter([
                'name'  => $entry['name'],
                'title' => $entry['title'],
                'phone' => $entry['phone'],
                'dept'  => $entry['dept'],
            ], static fn ($v) => $v !== ''),
            // The account the typed login matched; otherwise the login may have
            // been a sAMAccountName, and the mail attribute is matched instead.
            account: $user,
        );
        if ($result['user'] === null) {
            $this->session->setFlashdata('error', match ($result['refused']) {
                Users::REFUSED_CONFLICT   => 'Directory sign-in failed: that email conflicts with an existing account. Contact an administrator.',
                Users::REFUSED_ADMIN_LINK => 'That email belongs to a local administrator account. Sign in with its email and password instead.',
                Users::REFUSED_CREATE_OFF => 'Directory sign-in failed: no matching TicketHub account. Ask an administrator to invite you.',
                default                   => 'Directory sign-in failed: your directory account has no email address we can use.',
            });

            return null;
        }

        return $result['user'];
    }

    /**
     * Record an identity provider's ?error / ?error_description server-side,
     * truncated and stripped of control characters (they come from the URL).
     *
     * @param mixed $err the raw `error` query value (may be an array)
     */
    private function logIdpError(string $source, $err): void
    {
        $desc = $this->request->getGet('error_description');
        log_message('warning', '{source} sign-in returned an error: {err} — {desc}', [
            'source' => $source,
            'err'    => SsoErrors::forLog(is_string($err) ? $err : '(not a string)', 64),
            'desc'   => SsoErrors::forLog(is_string($desc) ? $desc : ''),
        ]);
    }

    // ---------- generic OpenID Connect (Google, Okta, Keycloak, …) ----------

    public function oidc(): RedirectResponse
    {
        if (! Oidc::enabled()) {
            $this->session->setFlashdata('error', 'Single sign-on is not enabled or not fully configured.');

            return redirect()->to('/login');
        }

        try {
            return redirect()->to(Oidc::authorizationUrl(site_url('auth/oidc/callback')));
        } catch (HTTPException $e) {
            // Network trouble reaching the discovery document: the curl error
            // (host names, addresses) is for the log, not the sign-in page.
            log_message('error', 'OIDC start failed: {msg}', ['msg' => $e->getMessage()]);
            $this->session->setFlashdata('error', 'Single sign-on failed: could not reach the identity provider.');

            return redirect()->to('/login');
        } catch (RuntimeException $e) {
            // Oidc's own refusals are worded for the person signing in.
            log_message('error', 'OIDC start failed: {msg}', ['msg' => $e->getMessage()]);
            $this->session->setFlashdata('error', 'Single sign-on failed: ' . $e->getMessage());

            return redirect()->to('/login');
        }
    }

    public function oidcCallback(): RedirectResponse
    {
        $label = Oidc::buttonLabel();
        if (($err = $this->request->getGet('error')) !== null && $err !== '') {
            // Anyone can put these parameters in a link: show a fixed sentence, log the raw values.
            $this->logIdpError('OIDC', $err);
            $this->session->setFlashdata('error', SsoErrors::message('Single sign-on', is_string($err) ? $err : ''));

            return redirect()->to('/login');
        }
        if (! Oidc::enabled()) {
            return redirect()->to('/login');
        }

        try {
            $claims = Oidc::handleCallback(
                (string) $this->request->getGet('code'),
                (string) $this->request->getGet('state'),
                site_url('auth/oidc/callback'),
            );
        } catch (HTTPException $e) {
            // Caught before RuntimeException, its parent: the curl error is for the log only.
            log_message('error', 'OIDC exception: {msg}', ['msg' => $e->getMessage()]);
            $this->session->setFlashdata('error', $label . ' failed: could not reach the identity provider.');

            return redirect()->to('/login');
        } catch (RuntimeException $e) {
            log_message('error', 'OIDC callback rejected: {msg}', ['msg' => $e->getMessage()]);
            $this->session->setFlashdata('error', $label . ' failed: ' . $e->getMessage());

            return redirect()->to('/login');
        }

        $email = strtolower(trim((string) ($claims['email'] ?? '')));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->session->setFlashdata('error', $label . ' failed: the provider returned no email address (add the "email" scope).');

            return redirect()->to('/login');
        }
        if (array_key_exists('email_verified', $claims) && ! filter_var($claims['email_verified'], FILTER_VALIDATE_BOOLEAN)) {
            $this->session->setFlashdata('error', $label . ' failed: your email address is not verified with the provider.');

            return redirect()->to('/login');
        }
        $name = trim((string) ($claims['name'] ?? trim(($claims['given_name'] ?? '') . ' ' . ($claims['family_name'] ?? '')))) ?: $email;

        return $this->ssoSignIn(
            'oidc',
            'oidc|' . rtrim(Settings::get('oidc_issuer'), '/') . '|' . (string) $claims['sub'],
            $email,
            $name,
            Oidc::roleFromClaims($claims),
            $label,
            // Linking to an account that already exists needs a positive
            // verification from the provider, not just the absence of a "no".
            filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );
    }

    /**
     * Shared tail of the OIDC and SAML callbacks: find or create the account
     * for a verified external identity (Users::provision: subject binding,
     * exact email matching, the local-administrator rule, role mapping), then
     * hand over to beginLogin().
     *
     * Specific to these two, on purpose:
     * - An optional "<provider>_allowed_domains" list restricts who may sign
     *   in at all (essential when the issuer is a public one like Google).
     * - "<provider>_autoprovision" (off by default) decides whether unknown
     *   people get an account.
     * - $canLinkExisting=false (the provider did not confirm the email)
     *   neither attaches to an existing account nor creates one.
     */
    private function ssoSignIn(string $provider, string $subject, string $email, string $name, ?string $mappedRole, string $label, bool $canLinkExisting = true): RedirectResponse
    {
        $email   = Users::normalize($email);
        $allowed = array_values(array_filter(array_map(
            static fn ($d) => strtolower(ltrim(trim($d), '@')),
            explode(',', Settings::get($provider . '_allowed_domains')),
        )));
        $domain = strtolower((string) substr((string) strrchr($email, '@'), 1));
        if ($allowed && ! in_array($domain, $allowed, true)) {
            Audit::log($provider . '.domain_refused', $email);
            $this->session->setFlashdata('error', $label . ' failed: accounts from ' . $domain . ' cannot sign in here.');

            return redirect()->to('/login');
        }

        $result = Users::provision(
            $provider,
            $email,
            $name,
            subject: $subject,
            mappedRole: $mappedRole,
            emailVerified: $canLinkExisting,
            mayCreate: Settings::get($provider . '_autoprovision', '0') === '1',
        );

        return $this->signInProvisioned($result, $provider, [
            Users::REFUSED_CONFLICT          => $label . ' failed: that email conflicts with an existing account. Contact an administrator.',
            Users::REFUSED_REBIND            => $label . ' failed: this account is linked to a different identity. Contact an administrator.',
            Users::REFUSED_UNVERIFIED_LINK   => $label . ' failed: the provider did not confirm your email address, so it cannot be linked to an existing account.',
            Users::REFUSED_UNVERIFIED_CREATE => $label . ' failed: the provider did not confirm your email address, so no account can be created for it.',
            Users::REFUSED_CREATE_OFF        => $label . ' failed: there is no TicketHub account for ' . $email . '. Ask an administrator to create one.',
            Users::REFUSED_INVALID           => $label . ' failed: the account details from the provider could not be saved. Contact an administrator.',
        ]);
    }

    // ---------- SAML 2.0 ----------

    public function saml(): RedirectResponse
    {
        if (! Saml::enabled()) {
            $this->session->setFlashdata('error', 'Single sign-on is not enabled or not fully configured.');

            return redirect()->to('/login');
        }

        try {
            $start  = Saml::beginLogin();
            $secure = $this->request->isSecure();
            // Ties the response to this browser (see Saml::processAcs). The IdP
            // answers with a cross-site POST, which only carries a cookie marked
            // SameSite=None — and browsers only accept that on a Secure cookie,
            // so the binding applies on HTTPS (always, in production).
            $this->response->setCookie([
                'name'     => 'th_saml', 'value' => $start['nonce'], 'expire' => 900,
                'path'     => '/', 'httponly' => true, 'secure' => $secure,
                'samesite' => $secure ? 'None' : 'Lax',
            ]);

            return redirect()->to($start['url'])->withCookies();
        } catch (Exception $e) {
            // The SAML toolkit throws its own Error for unusable settings and a
            // plain Exception from xmlseclibs when signing the request fails.
            log_message('error', 'SAML start failed: {msg}', ['msg' => $e->getMessage()]);
            $this->session->setFlashdata('error', 'Single sign-on failed: could not build the sign-in request.');

            return redirect()->to('/login');
        }
    }

    /**
     * Assertion Consumer Service — the IdP POSTs the signed response here.
     */
    public function samlAcs(): RedirectResponse
    {
        $label = Saml::buttonLabel();
        if (! Saml::enabled()) {
            return redirect()->to('/login');
        }

        try {
            $result = Saml::processAcs((string) ($this->request->getCookie('th_saml') ?? ''), $this->request->isSecure());
            $this->response->deleteCookie('th_saml');
        } catch (RuntimeException $e) {
            log_message('error', 'SAML sign-in rejected: {msg}', ['msg' => $e->getMessage()]);
            $this->session->setFlashdata('error', $label . ' failed: ' . $e->getMessage());

            return redirect()->to('/login');
        } catch (SamlError $e) {
            // Saml::processAcs() turns everything about the response itself into a
            // RuntimeException; what is left is the toolkit refusing our settings.
            log_message('error', 'SAML exception: {msg}', ['msg' => $e->getMessage()]);
            $this->session->setFlashdata('error', $label . ' failed: could not reach the identity provider.');

            return redirect()->to('/login');
        }

        $email = $result['email'];

        return $this->ssoSignIn(
            'saml',
            'saml|' . Settings::get('saml_idp_entity_id') . '|' . $result['nameId'],
            $email,
            $result['name'] !== '' ? $result['name'] : $email,
            Saml::roleFromAttributes($result['attributes']),
            $label,
        );
    }

    /**
     * SP metadata for the IdP to import — public, no session, no secrets.
     */
    public function samlMetadata(): ResponseInterface
    {
        if (! Saml::available()) {
            throw PageNotFoundException::forPageNotFound();
        }

        try {
            $xml = Saml::metadataXml();
        } catch (Exception $e) {
            // The toolkit's Error (unusable settings) or xmlseclibs' Exception (signing).
            log_message('error', 'SAML metadata generation failed: {msg}', ['msg' => $e->getMessage()]);

            return $this->response->setStatusCode(500)->setBody('Could not generate metadata.');
        }

        return $this->response->setContentType('text/xml')->setBody($xml);
    }

    /**
     * GET /logout: a link cannot carry a CSRF token, so it renders a tiny page
     * that immediately POSTs the real logout. Stops third-party pages from
     * signing people out with an <img src="/logout">.
     */
    public function logoutConfirm(): RedirectResponse|string
    {
        if (! $this->me) {
            return redirect()->to('/login');
        }

        return view('auth/logout');
    }

    public function logout(): RedirectResponse
    {
        $this->clearRememberCookie();
        $this->session->destroy();

        return redirect()->to('/login')->withCookies();
    }

    // ---------- forgot / reset password ----------

    public function forgot(): string
    {
        return view('auth/forgot', [
            'sent'  => $this->session->getFlashdata('sent'),
            'error' => $this->session->getFlashdata('error'),
        ]);
    }

    public function sendReset(): RedirectResponse
    {
        $email   = Users::normalize((string) $this->request->getPost('email'));
        $started = microtime(true);

        $throttler = service('throttler');
        if ($throttler->check('reset_' . md5($this->request->getIPAddress()), 5, MINUTE) === false) {
            $this->session->setFlashdata('error', 'Too many requests. Wait a minute, then try again.');

            return redirect()->to('/forgot');
        }
        if (! service('mailer')->configured()) {
            $this->session->setFlashdata('error', 'Email sending is not configured — ask an administrator to reset your password.');

            return redirect()->to('/forgot');
        }

        // Exact match only (see Users::byEmail): the loose column collation
        // would let "maya@tickethüb.co" find maya@tickethub.co's account.
        $user = Users::byEmail($email, true);
        // Accounts that sign in through a directory or identity provider never
        // get a local password by email — that would be a way around the
        // provider (a user disabled in AD, or the IdP's own MFA).
        if ($user && in_array($user['auth_provider'] ?? 'local', ['ldap', 'azure', 'oidc', 'saml'], true)) {
            Audit::log('password.reset_refused_sso', $user['email'], (int) $user['id']);
            $user = null;
        }
        // At most 3 reset emails per address per hour, whatever IP asks — the
        // per-IP limit alone let anyone rotating addresses mail-bomb an inbox.
        // Same response either way, so this reveals nothing.
        if ($user && $throttler->check('resetto_' . md5((string) $user['email']), 3, HOUR) === false) {
            Audit::log('password.reset_throttled', $email, (int) $user['id']);
            $user = null;
        }
        if ($user) {
            $to    = (string) $user['email']; // the stored address, never the typed one
            $token = bin2hex(random_bytes(24));
            $this->db->table('password_resets')->where('email', $to)->delete();
            $this->db->table('password_resets')->insert([
                'email'      => $to,
                'token_hash' => hash('sha256', $token),
                'expires_at' => date('Y-m-d H:i:s', time() + 3600),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $service = Branding::name();
            $sending = microtime(true);
            service('mailer')->send(
                $to,
                'Reset your ' . $service . ' password',
                'Hi ' . explode(' ', $user['name'])[0] . ",\n\nSomeone (hopefully you) asked to reset your " . $service . ' password.'
                . " The link below works once and expires in an hour:\n\n" . site_url('reset/' . $token)
                . "\n\nIf this was not you, ignore this message — nothing changes.\n\n— " . $service,
            );
            self::learnResetSendTime(microtime(true) - $sending);
            Audit::log('password.reset_requested', $email, (int) $user['id']);
        }
        // Same response, and about the same time, whether or not the account
        // exists: mail is sent while the request waits, so without this a
        // slow answer would mean "this address has an account".
        self::padResetResponse($started);
        // Same response whether or not the account exists.
        $this->session->setFlashdata('sent', 'If an account exists for ' . $email . ', a reset link is on its way. It expires in an hour.');

        return redirect()->to('/forgot');
    }

    /**
     * Keep a running average of how long a reset email takes to send.
     */
    private static function learnResetSendTime(float $seconds): void
    {
        $seconds = min(max($seconds, 0.0), 6.0);
        $avg     = cache('auth_reset_send_avg');
        cache()->save('auth_reset_send_avg', is_numeric($avg) ? 0.8 * (float) $avg + 0.2 * $seconds : $seconds, 30 * DAY);
    }

    /**
     * Hold the reset response until the usual send time (plus jitter) has
     * passed since $started, whichever branch was taken.
     */
    private static function padResetResponse(float $started): void
    {
        $avg    = cache('auth_reset_send_avg');
        $target = (is_numeric($avg) ? (float) $avg : 0.5) + random_int(0, 250) / 1000;
        $wait   = min($target, 6.0) - (microtime(true) - $started);
        if ($wait > 0 && ENVIRONMENT !== 'testing') {
            usleep((int) ($wait * 1_000_000));
        }
    }

    private function resetRow(string $token): ?array
    {
        $row = $this->db->table('password_resets')->where('token_hash', hash('sha256', $token))->get()->getRowArray();
        if (! $row || strtotime($row['expires_at']) < time()) {
            return null;
        }

        return $row;
    }

    public function reset(string $token): RedirectResponse|string
    {
        if (! $this->resetRow($token)) {
            $this->session->setFlashdata('error', 'That reset link is invalid or has expired. Request a new one.');

            return redirect()->to('/forgot');
        }

        return view('auth/reset', ['token' => $token, 'error' => $this->session->getFlashdata('error')]);
    }

    public function doReset(string $token): RedirectResponse
    {
        $row = $this->resetRow($token);
        if (! $row) {
            $this->session->setFlashdata('error', 'That reset link is invalid or has expired. Request a new one.');

            return redirect()->to('/forgot');
        }
        $pass    = (string) $this->request->getPost('password');
        $confirm = (string) $this->request->getPost('confirm');
        if ($problem = self::passwordProblem($pass, $row['email'])) {
            $this->session->setFlashdata('error', $problem);

            return redirect()->to('/reset/' . $token);
        }
        if ($pass !== $confirm) {
            $this->session->setFlashdata('error', 'The two passwords do not match.');

            return redirect()->to('/reset/' . $token);
        }
        $user = Users::byEmail((string) $row['email'], true);
        if (! $user) {
            $this->db->table('password_resets')->where('token_hash', $row['token_hash'])->delete();
            $this->session->setFlashdata('error', 'That reset link is invalid or has expired. Request a new one.');

            return redirect()->to('/forgot');
        }
        // By id: exactly the account the link was issued for, nothing the
        // collation happens to consider equal.
        $this->db->table('users')->where('id', $user['id'])->update([
            'password_hash'        => password_hash($pass, PASSWORD_DEFAULT),
            'remember_selector'    => null, 'remember_validator' => null, 'remember_expires' => null,
            'must_change_password' => 0,
        ]);
        // Every existing session for this account is now stale (see App\Filters\SessionEpoch).
        $this->db->table('users')->where('id', $user['id'])->set('session_epoch', 'session_epoch + 1', false)->update();
        $this->db->table('password_resets')->where('email', $user['email'])->delete();
        Audit::log('password.reset_completed', $row['email']);
        SecurityNotice::send((string) $user['email'], (string) ($user['name'] ?? ''), SecurityNotice::PASSWORD_RESET);
        $this->session->setFlashdata('error', '');
        $this->toast(lang('Auth.toast.passwordChanged'));

        return redirect()->to('/login');
    }
}
