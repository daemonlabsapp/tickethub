<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Enums\Role;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\CLIRequest;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Session\Session;

/**
 * "Remember me on this device": a th_remember cookie holding
 * selector:validator. The selector finds the account (users.remember_selector),
 * the validator is only ever stored as its SHA-256 (remember_validator), and
 * the expiry is kept server-side (remember_expires), since the cookie's own
 * Max-Age is up to the browser. The validator is rotated on every use, so a
 * copied cookie stops working the next time the real browser signs in with it.
 *
 * One device per account: issuing a cookie replaces the previous one.
 */
final class RememberMe
{
    public const COOKIE = 'th_remember';

    /**
     * Thirty days, for the cookie and the server-side expiry alike.
     */
    public const LIFETIME = 30 * 86400;

    /**
     * Staff accounts are remembered for a week.
     */
    public const STAFF_LIFETIME = 7 * 86400;

    /**
     * Accounts whose directory or identity provider decides who may sign in
     * are remembered for a day, so someone disabled there is out by tomorrow.
     */
    public const EXTERNAL_LIFETIME = 86400;

    /**
     * Seconds a remembered sign-in lasts for this account (role and
     * auth_provider), counted from the real sign-in: using the cookie rotates
     * it but never extends it.
     */
    public static function lifetimeFor(array $user): int
    {
        if (in_array($user['auth_provider'] ?? 'local', ['ldap', 'azure', 'oidc', 'saml'], true)) {
            return self::EXTERNAL_LIFETIME;
        }

        return Role::isStaff((string) ($user['role'] ?? '')) ? self::STAFF_LIFETIME : self::LIFETIME;
    }

    public function __construct(
        private readonly BaseConnection $db,
        private readonly CLIRequest|IncomingRequest $request,
        private readonly ResponseInterface $response,
    ) {
    }

    /**
     * Sign in from the remember-me cookie. Returns true when a session was
     * started (the cookie has then been rotated); a cookie that is expired or
     * no longer allowed is forgotten, anything else that does not match is
     * ignored.
     */
    public function signIn(Session $session): bool
    {
        $cookie = (string) ($this->request->getCookie(self::COOKIE) ?? '');
        if ($cookie === '' || substr_count($cookie, ':') !== 1) {
            return false;
        }
        [$selector, $validator] = explode(':', $cookie, 2);
        $user                   = $this->db->table('users')
            ->select('id, name, role, active, auth_provider, session_epoch, remember_validator, remember_expires')
            ->where('remember_selector', $selector)->get()->getRowArray();
        if (! $user || ! (int) $user['active'] || ! hash_equals((string) $user['remember_validator'], hash('sha256', $validator))) {
            return false;
        }
        // Server-side expiry: the cookie's own Max-Age is attacker-controllable.
        // A cookie issued under a longer allowance (before a role change, or
        // before this rule) is held to the account's allowance now.
        $expires = ! empty($user['remember_expires']) ? (int) strtotime($user['remember_expires']) : 0;
        $expires = min($expires, time() + self::lifetimeFor($user));
        if ($expires < time()) {
            $this->forget((int) $user['id']);

            return false;
        }
        // A cookie minted from a local-password sign-in must not outlive a
        // later "require single sign-on" policy that covers this account.
        if (in_array($user['auth_provider'] ?? 'local', ['local', '', null], true)
            && Users::localPasswordBlocked($user)) {
            $this->forget((int) $user['id']);

            return false;
        }
        $session->regenerate();
        // login_at starts the absolute session lifetime (SessionEpoch); no
        // auth_at, so sensitive actions still ask for the password (StepUp).
        $session->set(['user_id' => (int) $user['id'], 'role' => $user['role'], 'name' => $user['name'], 'session_epoch' => (int) ($user['session_epoch'] ?? 0), 'login_at' => time()]);
        $this->issue((int) $user['id'], $expires); // rotate the validator on every use, same expiry

        return true;
    }

    /**
     * Remember this device for the account: a fresh selector and validator,
     * replacing any earlier cookie.
     */
    public function issue(int $userId, ?int $expiresAt = null): void
    {
        if ($expiresAt === null) {
            $user      = $this->db->table('users')->select('role, auth_provider')->where('id', $userId)->get()->getRowArray() ?? [];
            $expiresAt = time() + self::lifetimeFor($user);
        }
        $selector  = bin2hex(random_bytes(9));
        $validator = bin2hex(random_bytes(24));
        $this->db->table('users')->where('id', $userId)->update([
            'remember_selector'  => $selector,
            'remember_validator' => hash('sha256', $validator),
            'remember_expires'   => date('Y-m-d H:i:s', $expiresAt),
        ]);
        // Secure flag follows the actual request scheme so it is set once on HTTPS.
        // SameSite comes from Config\Cookie (Lax): a Strict cookie would not be
        // sent when someone follows a link from a notification email.
        $this->response->setCookie(
            self::COOKIE,
            $selector . ':' . $validator,
            max(1, $expiresAt - time()),
            '',
            '/',
            '',
            $this->request instanceof IncomingRequest && $this->request->isSecure(),
            true,
        );
    }

    /**
     * Forget the remembered device: clear the account's token (when there is
     * an account) and delete the cookie.
     */
    public function forget(?int $userId): void
    {
        if ($userId) {
            self::revoke($this->db, $userId);
        }
        $this->response->deleteCookie(self::COOKIE);
    }

    /**
     * Clear an account's remember-me token, wherever its cookie is.
     */
    public static function revoke(BaseConnection $db, int $userId): void
    {
        $db->table('users')->where('id', $userId)->update([
            'remember_selector' => null, 'remember_validator' => null, 'remember_expires' => null,
        ]);
    }
}
