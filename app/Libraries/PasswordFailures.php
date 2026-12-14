<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Failed password attempts per account, whatever IP or session they come
 * from. Once an account reaches LIMIT failures, every check of its password
 * (sign-in, changing the password, confirming a 2FA change) pauses for
 * LOCK_SECONDS. The counter is shared: guesses at the "current password" box
 * of a hijacked session count against the same budget as guesses at /login.
 *
 * Except from a browser that has completed a sign-in to the account before
 * (KnownDevice): its failures have a counter of their own, the same LIMIT,
 * and the account's pause does not apply to it. Without that, anyone who
 * knows an address could keep its owner out by typing ten wrong passwords
 * every quarter of an hour. Pass the token KnownDevice::token() returns, or
 * null for an unknown browser.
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

    /**
     * A known browser's own counter.
     */
    public static function deviceKey(string $device): string
    {
        return 'loginfail_device_' . md5($device);
    }

    public static function locked(string $email, ?string $device = null): bool
    {
        return (int) cache(self::counter($email, $device)) >= self::LIMIT;
    }

    /**
     * Take one attempt from the allowance before checking a password: false
     * when none is left (paused). Counting first, under a lock, is what stops
     * a burst of parallel guesses all passing a separate locked() check
     * before any of them is recorded. A right password then clear()s it.
     */
    public static function reserve(string $email, ?string $device = null): bool
    {
        $key = self::counter($email, $device);

        return (bool) FileLock::serialize('password_failures', static function () use ($key): bool {
            $n = (int) cache($key);
            if ($n >= self::LIMIT) {
                return false;
            }
            cache()->save($key, $n + 1, self::LOCK_SECONDS);

            return true;
        });
    }

    public static function record(string $email, ?string $device = null): void
    {
        $key = self::counter($email, $device);
        FileLock::serialize('password_failures', static fn () => cache()->save($key, (int) cache($key) + 1, self::LOCK_SECONDS));
    }

    /**
     * After a right password: clears the counter that applied. A known
     * browser's success leaves the account's counter alone, so someone
     * guessing from elsewhere does not get a fresh allowance every time the
     * owner signs in.
     */
    public static function clear(string $email, ?string $device = null): void
    {
        cache()->delete(self::counter($email, $device));
    }

    /**
     * Minutes, rounded up, for messages.
     */
    public static function lockMinutes(): int
    {
        return (int) ceil(self::LOCK_SECONDS / MINUTE);
    }

    private static function counter(string $email, ?string $device): string
    {
        return $device === null ? self::key($email) : self::deviceKey($device);
    }
}
