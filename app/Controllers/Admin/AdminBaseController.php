<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\Mailer;
use App\Libraries\Users;

/**
 * Helpers several Admin tab controllers share. The routes put every Admin
 * controller behind the adminAuth filter; this class adds no access checks.
 */
abstract class AdminBaseController extends BaseController
{
    /**
     * Name and a valid, unused email for a new account (agent or person).
     * False after a warning toast.
     */
    protected function newUserAcceptable(array $p): bool
    {
        if (empty($p['name']) || empty($p['email'])) {
            $this->toast(lang('Admin.msg.users.nameEmailNeeded'), 'warn');

            return false;
        }
        if (! filter_var($p['email'], FILTER_VALIDATE_EMAIL)) {
            $this->toast(lang('Admin.msg.users.invalidEmail'), 'warn');

            return false;
        }
        // Look-alikes count as taken (Users::emailTaken): never a second account for one mailbox.
        if (Users::emailTaken((string) $p['email'])) {
            $this->toast(lang('Admin.msg.users.emailTaken'), 'warn');

            return false;
        }

        return true;
    }

    /**
     * A one-off password nobody has to remember: they must change it at first sign-in.
     */
    protected function randomPassword(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(12)), '+/', 'Aa'), '=');
    }

    /**
     * Email a new account its temporary password. False when mail is off or the send failed.
     */
    protected function sendInvite(string $name, string $email, string $temp): bool
    {
        return Mailer::send(
            $email,
            'Your TicketHub account',
            'Hi ' . explode(' ', $name)[0] . ",\n\nAn account has been created for you.\n\n"
            . 'Sign in at: ' . site_url('login') . "\nEmail: " . $email . "\nTemporary password: " . $temp
            . "\n\nYou will be asked to choose your own password straight away.\n\n— TicketHub",
        );
    }

    /**
     * Email the temporary password when mail works; otherwise return it once so the
     * admin can pass it on out of band. Never a shared, guessable default.
     */
    protected function inviteMessage(string $name, string $email, string $temp): string
    {
        return $this->sendInvite($name, $email, $temp)
            ? lang('Admin.msg.users.inviteEmailed', [$email])
            : lang('Admin.msg.users.inviteNoMail', [$temp]);
    }
}
