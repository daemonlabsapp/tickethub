<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\HTTP\CLIRequest;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Browsers that have completed a sign-in to an account: a th_device cookie
 * holding a random token, registered server-side (in the cache) against the
 * accounts it signed in to. PasswordFailures counts a known browser's failed
 * passwords on its own, so someone guessing at an account from elsewhere,
 * who pauses it for everyone else, does not lock its owner out of the
 * browser they always use (the "device cookie" defence OWASP describes).
 *
 * Being known never skips a password check, 2FA or a throttle: it only
 * decides which failure counter applies. When the cache is cleared every
 * browser simply becomes unknown again until its next sign-in.
 */
final class KnownDevice
{
    public const COOKIE = 'th_device';

    /**
     * 180 days, for the cookie and the server-side registration alike.
     */
    public const LIFETIME = 180 * DAY;

    /**
     * Accounts one browser is remembered for (a shared computer); the oldest
     * drops off.
     */
    private const MAX_ACCOUNTS = 5;

    /**
     * The request's device token when that browser is known for this account,
     * else null.
     */
    public static function token(CLIRequest|IncomingRequest $request, string $email): ?string
    {
        $token = self::cookie($request);
        if ($token === null) {
            return null;
        }

        return in_array(self::account($email), self::accounts($token), true) ? $token : null;
    }

    /**
     * Remember this browser for the account, after a completed sign-in.
     */
    public static function remember(CLIRequest|IncomingRequest $request, ResponseInterface $response, string $email): void
    {
        $token    = self::cookie($request) ?? bin2hex(random_bytes(16));
        $accounts = array_values(array_diff(self::accounts($token), [self::account($email)]));
        $accounts = array_slice([...$accounts, self::account($email)], -self::MAX_ACCOUNTS);
        cache()->save(self::key($token), $accounts, self::LIFETIME);
        // Same flags as the remember-me cookie: HttpOnly, Secure on HTTPS,
        // SameSite from Config\Cookie.
        $response->setCookie(
            self::COOKIE,
            $token,
            self::LIFETIME,
            '',
            '/',
            '',
            $request instanceof IncomingRequest && $request->isSecure(),
            true,
        );
    }

    private static function cookie(CLIRequest|IncomingRequest $request): ?string
    {
        $token = $request instanceof IncomingRequest ? (string) ($request->getCookie(self::COOKIE) ?? '') : '';

        return preg_match('/^[0-9a-f]{32}$/', $token) === 1 ? $token : null;
    }

    /**
     * @return list<string>
     */
    private static function accounts(string $token): array
    {
        $accounts = cache(self::key($token));

        return is_array($accounts) ? array_values(array_filter($accounts, 'is_string')) : [];
    }

    private static function account(string $email): string
    {
        return md5(Users::normalize($email));
    }

    private static function key(string $token): string
    {
        return 'knowndevice_' . hash('sha256', $token);
    }
}
