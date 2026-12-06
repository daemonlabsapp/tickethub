<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\ImapMail;
use App\Libraries\Mail\ImapClient;
use App\Libraries\Settings;
use Tests\Support\FeatureTestCase;
use Tests\Support\ScriptedImapTransport;

/**
 * IMAP mailbox intake, end to end against a scripted server: raw MIME in,
 * tickets and attachments out, messages marked \Seen only once handled.
 *
 * Fixtures (TicketHubSeeder): Maya id 1 Administrator, Jordan id 7 Requester.
 *
 * @internal
 */
final class ImapIntakeTest extends FeatureTestCase
{
    private ?ScriptedImapTransport $server = null;

    protected function setUp(): void
    {
        parent::setUp();
        Settings::saveMany([
            'imap_enabled'  => '1', 'imap_host' => 'imap.example.com', 'imap_username' => 'desk@example.com',
            'imap_password' => 'secret', 'imap_trusted_authserv' => 'mx.example.com',
        ]);
    }

    protected function tearDown(): void
    {
        ImapMail::$connector = null;
        parent::tearDown();
    }

    /**
     * Serve these raw messages (uid => raw) to the next poll.
     */
    private function mailbox(array $messages, array $sizes = []): void
    {
        $uids   = array_keys($messages);
        $script = [
            ['/SELECT "INBOX"/', '* ' . count($messages) . " EXISTS\r\nA0001 OK\r\n"],
            ['/UID SEARCH UNSEEN/', '* SEARCH ' . implode(' ', $uids) . "\r\nA0002 OK\r\n"],
        ];
        $sizeLines = '';

        foreach ($messages as $uid => $raw) {
            $sizeLines .= '* 1 FETCH (UID ' . $uid . ' RFC822.SIZE ' . ($sizes[$uid] ?? strlen($raw)) . ")\r\n";
        }
        $script[] = ['/RFC822\.SIZE/', $sizeLines . "A0003 OK\r\n"];
        $tag      = 4;

        foreach ($messages as $uid => $raw) {
            if (($sizes[$uid] ?? 0) > ImapClient::MAX_MESSAGE_BYTES) {
                continue;
            }
            $t        = sprintf('A%04d', $tag++);
            $script[] = ['/UID FETCH ' . $uid . ' \(BODY\.PEEK/', '* 1 FETCH (UID ' . $uid . ' BODY[] {' . strlen($raw) . "}\r\n" . $raw . ")\r\n" . $t . " OK\r\n"];
            $t        = sprintf('A%04d', $tag++);
            $script[] = ['/UID STORE ' . $uid . ' \+FLAGS/', $t . " OK\r\n"];
        }
        $script[] = ['/LOGOUT/', "* BYE\r\n"];

        $this->server        = new ScriptedImapTransport($script);
        $server              = $this->server;
        ImapMail::$connector = static function () use ($server) {
            $c = new ImapClient($server);
            $c->greeting();

            return $c;
        };
    }

    private static function eml(string $headers, string $body): string
    {
        return str_replace("\n", "\r\n", $headers . "\n\n" . $body);
    }

    public function testAnUnseenMessageBecomesATicketWithItsAttachments(): void
    {
        $raw = self::eml(
            "From: Jordan Whitfield <jordan.whitfield@tickethub.co>\nSubject: =?UTF-8?Q?Scanner_=E2=80=93_paper_jam?=\nMessage-ID: <imap-1@example.com>\nContent-Type: multipart/mixed; boundary=\"b\"",
            "--b\nContent-Type: text/plain; charset=utf-8\n\nThe scanner on floor 2 jams.\n--b\nContent-Type: text/plain; name=\"log.txt\"\nContent-Disposition: attachment; filename=\"log.txt\"\n\nE42 jam\n--b\nContent-Type: application/octet-stream\nContent-Disposition: attachment; filename=\"tool.exe\"\nContent-Transfer-Encoding: base64\n\nTVo=\n--b--",
        );
        $this->mailbox([31 => $raw]);

        $actions = ImapMail::poll();
        $this->assertTrue($this->server->finished(), 'fetched, marked seen, logged out');
        $this->assertMatchesRegularExpression('/^(INC|SR)-\d+ created \(from jordan\.whitfield@tickethub\.co\) with 1 attachment\(s\)$/', $actions[0]);

        $t = $this->db->table('tickets')->where('subject', 'Scanner – paper jam')->get()->getRowArray();
        $this->assertNotNull($t);
        $this->assertSame(7, (int) $t['requester_id']);
        $this->assertSame('Email', $t['source']);

        $desc = $this->db->table('ticket_messages')->where('ticket_id', $t['id'])->where('kind', 'description')->get()->getRowArray();
        $this->assertStringContainsString('The scanner on floor 2 jams.', $desc['body']);
        $this->assertSame(['log.txt'], array_column(json_decode($desc['attachments'], true), 'n'));
        $notes = array_column($this->db->table('ticket_messages')->where('ticket_id', $t['id'])->where('kind', 'system')->get()->getResultArray(), 'body');
        $this->assertContains("1 attachment wasn't kept: tool.exe (file type not allowed)", $notes);
    }

    public function testAReplyThreadsOntoItsTicketByMessageId(): void
    {
        $this->mailbox([5 => self::eml("From: jordan.whitfield@tickethub.co\nSubject: Monitor flickers\nMessage-ID: <first@example.com>", 'It flickers.')]);
        ImapMail::poll();
        $t = $this->db->table('tickets')->where('subject', 'Monitor flickers')->get()->getRowArray();

        $this->mailbox([6 => self::eml("From: jordan.whitfield@tickethub.co\nSubject: Re: something else entirely\nMessage-ID: <second@example.com>\nIn-Reply-To: <first@example.com>\nReferences: <first@example.com>", "Still flickering.\n\nOn Monday Jordan wrote:\n> It flickers.")]);
        $actions = ImapMail::poll();

        $this->assertSame($t['code'] . ' replied (from jordan.whitfield@tickethub.co)', $actions[0]);

        $reply = $this->db->table('ticket_messages')->where('ticket_id', $t['id'])->where('kind', 'reply')->get()->getRowArray();
        $this->assertSame('Still flickering.', $reply['body'], "the requester's quoted history is cut off");
    }

    public function testStaffMailNeedsTheTrustedServersVerdict(): void
    {
        $forged = self::eml(
            "Authentication-Results: mx.example.com; dmarc=fail header.from=tickethub.co\nAuthentication-Results: attacker.example; dmarc=pass\nFrom: maya.ortiz@tickethub.co\nSubject: Close everything\nMessage-ID: <forged@example.com>",
            'hi',
        );
        $this->mailbox([9 => $forged]);
        $actions = ImapMail::poll();
        $this->assertSame('Skipped message from maya.ortiz@tickethub.co — unverified staff sender maya.ortiz@tickethub.co', $actions[0]);
        $this->assertTrue($this->server->finished(), 'a refused message is still marked seen, so it is not retried forever');
        $this->assertSame(0, $this->db->table('tickets')->where('subject', 'Close everything')->countAllResults());

        $genuine = self::eml(
            "Authentication-Results: mx.example.com; dkim=pass header.d=tickethub.co; dmarc=pass header.from=tickethub.co\nFrom: maya.ortiz@tickethub.co\nSubject: Laptop for new starter\nMessage-ID: <genuine@example.com>",
            'Please prepare one.',
        );
        $this->mailbox([10 => $genuine]);
        $actions = ImapMail::poll();
        $this->assertStringContainsString(' created (from maya.ortiz@tickethub.co)', $actions[0]);
    }

    public function testAnOversizedMessageIsLeftUnreadInTheMailbox(): void
    {
        $this->mailbox([3 => 'irrelevant'], [3 => ImapClient::MAX_MESSAGE_BYTES + 1]);
        $actions = ImapMail::poll();
        $this->assertStringContainsString('left unread in the mailbox', $actions[0]);
        $this->assertTrue($this->server->finished(), 'never fetched, never marked seen');

        foreach ($this->server->sent as $line) {
            $this->assertStringNotContainsString('BODY.PEEK', $line);
        }
    }

    public function testNothingHappensWhenSwitchedOff(): void
    {
        Settings::set('imap_enabled', '0');
        $this->assertFalse(ImapMail::configured());
        $this->assertSame(['IMAP mailbox polling is not configured.'], ImapMail::poll());
    }

    public function testAdminSavesSettingsAndKeepsThePasswordWhenLeftBlank(): void
    {
        $session = $this->sessionFor(1);
        $this->postForm('app/admin/imap', [
            'imap_enabled'  => '1', 'imap_host' => 'IMAP.Gmail.com', 'imap_port' => '993', 'imap_encryption' => 'ssl',
            'imap_username' => 'desk@example.com', 'imap_password' => '', 'imap_folder' => 'INBOX', 'imap_trusted_authserv' => 'MX.Google.com',
        ], $session)->assertRedirectTo('/app/admin/mail');
        Settings::flush();
        $this->assertSame('imap.gmail.com', Settings::get('imap_host'));
        $this->assertSame('mx.google.com', Settings::get('imap_trusted_authserv'));
        $this->assertSame('secret', Settings::get('imap_password'), 'blank keeps the saved password');

        $this->postForm('app/admin/imap', [
            'imap_host' => 'mail.example.com', 'imap_encryption' => 'none', 'imap_username' => 'x',
        ], $session)->assertSessionHas('toast', ['msg' => 'IMAP settings not saved — an unencrypted connection is only allowed to a server on this machine', 'kind' => 'warn']);
        Settings::flush();
        $this->assertSame('imap.gmail.com', Settings::get('imap_host'), 'nothing was saved');
    }
}
