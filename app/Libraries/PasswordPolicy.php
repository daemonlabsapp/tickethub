<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * The one password rule for every place a password can be set: sign-up by
 * an administrator, a reset link, Account → Password and `spark tickethub:setup`.
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 12;

    /**
     * Words that make a password easy to guess, wherever they appear in it.
     */
    private const DENY = ['password', 'passw0rd', 'tickethub', 'letmein', 'welcome', 'qwerty', '123456'];

    /**
     * Why this password is not acceptable, or null when it is.
     */
    public static function problem(string $password, string $email = ''): ?string
    {
        if (strlen($password) < self::MIN_LENGTH) {
            return 'Use at least 12 characters.';
        }
        $lower = strtolower($password);
        $local = strtolower(explode('@', $email)[0] ?? '');

        foreach (self::DENY as $bad) {
            if (str_contains($lower, $bad)) {
                return 'That password is too easy to guess.';
            }
        }
        if ($local !== '' && strlen($local) > 3 && str_contains($lower, $local)) {
            return 'Do not use your email address in the password.';
        }

        return null;
    }
}
