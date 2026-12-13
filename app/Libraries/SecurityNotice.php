<?php

declare(strict_types=1);

namespace App\Libraries;

use Throwable;

/**
 * "Your account changed" emails: the owner hears of a password change or
 * reset and of two-factor being turned on, off or reset, so a change they did
 * not make is noticed. Sent only when outgoing mail is set up; never fatal.
 */
final class SecurityNotice
{
    public const PASSWORD_CHANGED = 'password_changed';
    public const PASSWORD_RESET   = 'password_reset';
    public const MFA_ENABLED      = 'mfa_enabled';
    public const MFA_DISABLED     = 'mfa_disabled';
    public const MFA_RESET        = 'mfa_reset';
    public const RECOVERY_CODES   = 'recovery_codes';
    private const TEXT            = [
        self::PASSWORD_CHANGED => ['Your password was changed', 'The password for your account was changed.'],
        self::PASSWORD_RESET   => ['Your password was reset', 'The password for your account was reset with an emailed link.'],
        self::MFA_ENABLED      => ['Two-factor authentication is on', 'Two-factor authentication was turned on for your account.'],
        self::MFA_DISABLED     => ['Two-factor authentication is off', 'Two-factor authentication was turned off for your account.'],
        self::MFA_RESET        => ['Two-factor authentication was reset', 'An administrator reset two-factor authentication for your account. You will be asked to set it up again.'],
        self::RECOVERY_CODES   => ['New recovery codes', 'New two-factor recovery codes were made for your account. The old ones no longer work.'],
    ];

    public static function send(string $email, string $name, string $what): void
    {
        if ($email === '' || ! isset(self::TEXT[$what]) || ! service('mailer')->configured()) {
            return;
        }
        [$subject, $line] = self::TEXT[$what];
        $service          = Branding::name();

        try {
            service('mailer')->send(
                $email,
                $subject . ' — ' . $service,
                'Hi ' . explode(' ', trim($name) ?: 'there')[0] . ",\n\n" . $line . ' (' . date('j M Y, H:i T') . ")\n\n"
                . "If this was you, there is nothing to do.\n\nIf it was not, sign in and change your password now, or ask your administrator to lock the account:\n"
                . site_url('login') . "\n\n— " . $service,
            );
        } catch (Throwable $e) {
            // Deliberately broad: the change itself is done; a mail failure must not undo it.
            log_message('error', 'Security notice ({what}) could not be sent: {msg}', ['what' => $what, 'msg' => $e->getMessage()]);
        }
    }
}
