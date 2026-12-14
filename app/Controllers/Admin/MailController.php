<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Libraries\Audit;
use App\Libraries\GraphMail;
use App\Libraries\ImapMail;
use App\Libraries\Mail\ImapClient;
use App\Libraries\Mailer;
use App\Libraries\Settings;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * Admin → Email settings (the `mail` tab): outgoing mail (SMTP or Microsoft
 * Graph) and the three ways mail comes in — the inbound webhook, a Microsoft
 * 365 mailbox read through Graph, and an IMAP mailbox.
 */
class MailController extends AdminBaseController
{
    // ---------- outgoing ----------

    public function save(): RedirectResponse
    {
        $p   = $this->request->getPost();
        $str = static fn (string $k): string => is_string($p[$k] ?? null) ? trim($p[$k]) : '';

        $transport = in_array($str('mail_transport'), Mailer::TRANSPORTS, true) ? $str('mail_transport') : 'smtp';
        $from      = $str('mail_from_email');
        if ($from !== '' && ! Mailer::validAddress($from)) {
            $this->toast(lang('Admin.msg.mail.fromInvalid'), 'warn');

            return redirect()->to('/app/admin/mail');
        }
        $port = (int) $str('mail_port');

        Settings::saveMany([
            'mail_enabled'    => isset($p['mail_enabled']) ? '1' : '0',
            'mail_transport'  => $transport,
            'mail_host'       => $str('mail_host'),
            'mail_port'       => $port >= 1 && $port <= 65535 ? (string) $port : '587',
            'mail_username'   => $str('mail_username'),
            'mail_password'   => is_string($p['mail_password'] ?? null) ? $p['mail_password'] : '',
            'mail_encryption' => in_array($str('mail_encryption'), ['tls', 'ssl', 'none'], true) ? $str('mail_encryption') : 'tls',
            'mail_from_email' => $from,
            'mail_from_name'  => Mailer::headerText($str('mail_from_name')),
        ], ['mail_password']);
        Audit::log('admin.mail_saved', 'enabled=' . (isset($p['mail_enabled']) ? '1' : '0') . ' transport=' . $transport
            . ($transport === 'smtp' ? ' host=' . $str('mail_host') : ' from=' . $from));

        if ($transport === 'graph' && isset($p['mail_enabled']) && ! Mailer::configured()) {
            $this->toast(lang('Admin.msg.mail.graphIncomplete'), 'warn');
        } else {
            $this->toast(lang('Admin.msg.mail.saved'));
        }

        return redirect()->to('/app/admin/mail');
    }

    public function test(): RedirectResponse
    {
        $graph = Mailer::transport() === 'graph';
        if (! Mailer::configured()) {
            $this->toast($graph
                ? lang('Admin.msg.mail.testNeedsGraph')
                : lang('Admin.msg.mail.testNeedsSmtp'), 'warn');

            return redirect()->to('/app/admin/mail');
        }
        $ok = Mailer::send(
            $this->me['email'],
            'TicketHub test email',
            "This is a test message from TicketHub.\n\nIf you are reading it, the " . ($graph ? 'Microsoft 365 (Graph)' : 'SMTP')
            . " settings work.\n\nSent " . date('j M Y, H:i') . ' to ' . $this->me['email'] . '.',
        );
        if ($ok) {
            $this->toast($graph
                ? lang('Admin.msg.mail.testSentGraph', [$this->me['email']])
                : lang('Admin.msg.mail.testSent', [$this->me['email']]));
        } elseif ($graph) {
            $this->toast(lang('Admin.msg.mail.testGraphFailed', [Mailer::lastError() ?? lang('Admin.msg.mail.unknownError')]), 'bad');
        } else {
            $this->toast(lang('Admin.msg.mail.testFailed'), 'bad');
        }

        return redirect()->to('/app/admin/mail');
    }

    // ---------- inbound webhook ----------

    public function saveInbound(): RedirectResponse
    {
        $p        = $this->request->getPost();
        $authserv = strtolower(trim((string) ($p['inbound_trusted_authserv'] ?? '')));
        if ($authserv !== '' && ! preg_match('/^[a-z0-9.\-_]{1,253}$/', $authserv)) {
            $this->toast(lang('Admin.msg.mail.inboundBadAuthserv'), 'warn');

            return redirect()->to('/app/admin/mail');
        }
        Settings::set('inbound_trusted_authserv', $authserv);
        Settings::set('inbound_email_enabled', isset($p['inbound_email_enabled']) ? '1' : '0');
        Settings::set('inbound_unknown_policy', ($p['inbound_unknown_policy'] ?? '') === 'drop' ? 'drop' : 'create');
        Settings::set('inbound_unverified_policy', ($p['inbound_unverified_policy'] ?? '') === 'drop' ? 'drop' : 'mark');
        Settings::set('inbound_reopen_days', (string) max(0, min(365, (int) ($p['inbound_reopen_days'] ?? 5))));
        if (isset($p['regenerate'])) {
            Settings::set('inbound_email_secret', bin2hex(random_bytes(16)));
            Audit::log('admin.inbound_secret_rotated');
            $this->toast(lang('Admin.msg.mail.inboundSavedSecret'));
        } else {
            $this->toast(lang('Admin.msg.mail.inboundSaved'));
        }
        Audit::log('admin.inbound_saved', 'enabled=' . (isset($p['inbound_email_enabled']) ? '1' : '0'));

        return redirect()->to('/app/admin/mail');
    }

    // ---------- Microsoft 365 mailbox (Graph) ----------

    public function saveGraph(): RedirectResponse
    {
        $p = $this->request->getPost();
        Settings::saveMany([
            'graph_inbound_enabled' => isset($p['graph_inbound_enabled']) ? '1' : '0',
            'graph_mailbox'         => strtolower(trim((string) ($p['graph_mailbox'] ?? ''))),
        ]);
        Audit::log('admin.graph_saved', 'enabled=' . (isset($p['graph_inbound_enabled']) ? '1' : '0') . ' mailbox=' . ($p['graph_mailbox'] ?? ''));
        $this->toast(lang('Admin.msg.mail.graphSaved'));

        return redirect()->to('/app/admin/mail');
    }

    public function fetchGraph(): RedirectResponse
    {
        if (! GraphMail::configured()) {
            $this->toast(lang('Admin.msg.mail.graphNotConfigured'), 'warn');

            return redirect()->to('/app/admin/mail');
        }
        $actions = GraphMail::poll();
        Audit::log('admin.graph_fetch', count($actions) . ' line(s)');
        $this->pollToast($actions);

        return redirect()->to('/app/admin/mail');
    }

    // ---------- IMAP mailbox ----------

    public function saveImap(): RedirectResponse
    {
        $p          = $this->request->getPost();
        $host       = strtolower(trim((string) ($p['imap_host'] ?? '')));
        $encryption = array_key_exists($p['imap_encryption'] ?? '', ImapMail::ENCRYPTIONS) ? $p['imap_encryption'] : 'ssl';
        $port       = trim((string) ($p['imap_port'] ?? ''));
        $folder     = trim((string) ($p['imap_folder'] ?? ''));
        $authserv   = strtolower(trim((string) ($p['imap_trusted_authserv'] ?? '')));
        $problem    = match (true) {
            $host !== '' && ! preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$|^\[?[0-9a-f:.]+\]?$/', $host) => lang('Admin.msg.mail.imapBadHost'),
            $port !== '' && (! ctype_digit($port) || (int) $port < 1 || (int) $port > 65535)                                                               => lang('Admin.msg.mail.imapBadPort'),
            $encryption === 'none' && $host !== '' && ! ImapClient::isLoopback($host)                                                                      => lang('Admin.msg.mail.imapPlaintext'),
            mb_strlen($folder) > 200 || preg_match('/[\x00-\x1F\x7F]/', $folder) === 1                                                                     => lang('Admin.msg.mail.imapBadFolder'),
            $authserv !== '' && ! preg_match('/^[a-z0-9.\-_]{1,253}$/', $authserv)                                                                         => lang('Admin.msg.mail.imapBadAuthserv'),
            default                                                                                                                                        => null,
        };
        if ($problem !== null) {
            $this->toast($problem, 'warn');

            return redirect()->to('/app/admin/mail');
        }
        Settings::saveMany([
            'imap_enabled'          => isset($p['imap_enabled']) ? '1' : '0',
            'imap_host'             => $host,
            'imap_port'             => $port,
            'imap_encryption'       => $encryption,
            'imap_username'         => (string) ($p['imap_username'] ?? ''),
            'imap_password'         => (string) ($p['imap_password'] ?? ''),
            'imap_folder'           => $folder,
            'imap_trusted_authserv' => $authserv,
        ], ['imap_password']);
        Audit::log('admin.imap_saved', 'enabled=' . (isset($p['imap_enabled']) ? '1' : '0') . ' host=' . $host . ' folder=' . ($folder ?: 'INBOX'));
        $this->toast(lang('Admin.msg.mail.imapSaved'));

        return redirect()->to('/app/admin/mail');
    }

    public function testImap(): RedirectResponse
    {
        $result = ImapMail::test();
        $this->toast($result, str_starts_with($result, 'Connected') ? 'ok' : 'warn');

        return redirect()->to('/app/admin/mail');
    }

    public function fetchImap(): RedirectResponse
    {
        if (! ImapMail::configured()) {
            $this->toast(lang('Admin.msg.mail.imapNotConfigured'), 'warn');

            return redirect()->to('/app/admin/mail');
        }
        $actions = ImapMail::poll();
        Audit::log('admin.imap_fetch', count($actions) . ' line(s)');
        $this->pollToast($actions);

        return redirect()->to('/app/admin/mail');
    }

    /**
     * The first lines of a mailbox poll as a toast; a warning when the first reads like a failure.
     *
     * @param list<string> $lines
     */
    private function pollToast(array $lines): void
    {
        $first = strtolower($lines[0] ?? '');
        $this->toast(
            implode(' · ', array_slice($lines, 0, 3)) . (count($lines) > 3 ? ' …' : ''),
            str_contains($first, 'error') || str_contains($first, 'could not') ? 'warn' : 'ok',
        );
    }
}
