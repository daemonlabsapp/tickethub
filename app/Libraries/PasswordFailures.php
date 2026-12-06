<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Failed password attempts per account, whatever IP or session they come
 * from. Once an account reaches LIMIT failures, every check of its password
 * (sign-in, changing the password, confirming a 2FA change) pauses for
 * LOCK_SECONDS. The counter is shared: guesses at the "current password" box
 * of a hijacked session count against the same budget as guesses at /login.
 */
final class PasswordFailures
{
    public const LIMIT        = 10;
    public const LOCK_SECONDS = 15 * MINUTE;

    /**
     * The cache key AuthController::attempt() has always used ("loginfail_" + md5 of the normalised email).
     */
    public static function key(string $email): string
    {
        return 'loginfail_' . md5(Users::normalize($email));
    }

    public static function locked(string $email): bool
    {
        return (int) cache(self::key($email)) >= self::LIMIT;
    }

    public static function record(string $email): void
    {
        $key = self::key($email);
        cache()->save($key, (int) cache($key) + 1, self::LOCK_SECONDS);
    }

    public static function clear(string $email): void
    {
        cache()->delete(self::key($email));
    }

    /**
     * Minutes, rounded up, for messages.
     */
    public static function lockMinutes(): int
    {
        return (int) ceil(self::LOCK_SECONDS / MINUTE);
    }
}
