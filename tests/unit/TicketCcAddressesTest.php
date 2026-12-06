<?php

use App\Libraries\GraphMail;
use App\Libraries\Mail\MimeMessage;
use App\Libraries\TicketCc;
use App\Libraries\TicketIntake;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Cc on tickets, the pure parts: reading address lists out of To/Cc
 * headers, the intake filter (desk addresses, staff, requester, duplicates,
 * invalid, the limit, auto-replies) and which templates copy the list.
 *
 * @internal
 */
final class TicketCcAddressesTest extends CIUnitTestCase
{
    public function testParseListReadsHeaderValues(): void
    {
        $this->assertSame(
            ['jo@example.com', 'b@example.org', 'c@example.net', 'd@example.com'],
            TicketCc::parseList([
                '"Doe, Jo" <Jo@Example.com>, b@example.org',
                'c@example.net (Carla), =?UTF-8?Q?D=C3=A9sir=C3=A9e?= <d@example.com>',
            ]),
        );
        $this->assertSame(['x@example.com'], TicketCc::parseList('"x@example.com" <x@example.com>'), 'an address used as a display name is not read twice');
        $this->assertSame(['a@example.com'], TicketCc::parseList([['emailAddress' => ['address' => 'A@example.com']], 42, null]));
        $this->assertSame([], TicketCc::parseList(null));
        $this->assertSame([], TicketCc::parseList('undisclosed-recipients:;'));
    }

    public function testFoldedMimeHeadersAreRead(): void
    {
        $m = MimeMessage::parse(str_replace(
            "\n",
            "\r\n",
            "From: a@example.com\nTo: Desk <desk@example.com>, Partner <partner@outside.example>\nCc: \"Boss, The\" <boss@example.com>,\n devin@example.com\nSubject: x\n\nbody",
        ));

        $this->assertSame(
            ['desk@example.com', 'partner@outside.example', 'boss@example.com', 'devin@example.com'],
            TicketCc::parseList(array_merge($m->rawHeaders('to'), $m->rawHeaders('cc'))),
        );
    }

    public function testNormaliseLowerCasesAndRejectsJunk(): void
    {
        $this->assertSame('jo@example.com', TicketCc::normalise('  <Jo@Example.COM> '));
        $this->assertSame('', TicketCc::normalise('not an address'));
        $this->assertSame('', TicketCc::normalise("a@example.com\r\nBcc: x@evil.example"));
        $this->assertSame('', TicketCc::normalise('a@example.com, b@example.com'));
        $this->assertSame('', TicketCc::normalise(str_repeat('a', 250) . '@example.com'));
    }

    public function testFilterDropsExcludedDuplicatesAndInvalid(): void
    {
        $kept = TicketCc::filter(
            ['Desk@TicketHub.co', 'jordan@example.com', 'boss@example.com', 'BOSS@example.com', 'nonsense', 'agent@tickethub.co', 'peer@example.com'],
            ['desk@tickethub.co', 'Jordan@example.com', 'agent@tickethub.co'],
        );

        $this->assertSame(['boss@example.com', 'peer@example.com'], $kept);
    }

    public function testFilterKeepsAtMostTheLimit(): void
    {
        $many = [];

        for ($i = 1; $i <= 14; $i++) {
            $many[] = 'p' . $i . '@example.com';
        }
        $kept = TicketCc::filter($many, []);

        $this->assertCount(TicketCc::MAX, $kept);
        $this->assertSame('p1@example.com', $kept[0]);
        $this->assertSame('p10@example.com', $kept[9]);
        $this->assertSame(['p1@example.com', 'p2@example.com'], TicketCc::filter($many, [], 2));
    }

    public function testNothingIsKeptFromAnAutomatedMail(): void
    {
        $this->assertSame([], TicketCc::filter(['boss@example.com'], [], TicketCc::MAX, true));

        // The same guard intake uses for auto-replies, bulk and list mail.
        $this->assertNotNull(TicketIntake::automatedReason('Hello', ['Auto-Submitted' => 'auto-replied']));
        $this->assertNotNull(TicketIntake::automatedReason('Hello', ['precedence' => 'bulk']));
        $this->assertNotNull(TicketIntake::automatedReason('Hello', ['Precedence' => 'list']));
        $this->assertNotNull(TicketIntake::automatedReason('Out of office: back Monday', []));
        $this->assertNull(TicketIntake::automatedReason('Printer on fire', ['Auto-Submitted' => 'no']));
    }

    public function testDeskAddressesComeFromTheMailSettings(): void
    {
        $this->assertSame(
            ['desk@tickethub.co', 'm365@tickethub.co', 'imap@tickethub.co'],
            TicketCc::deskAddresses([
                'mail_from_email' => 'Desk@TicketHub.co', 'graph_mailbox' => 'm365@tickethub.co',
                'imap_username'   => 'imap@tickethub.co', 'mail_username' => 'smtp-relay-user',
            ]),
        );
        $this->assertSame([], TicketCc::deskAddresses([]));
    }

    public function testOutgoingSkipsPeopleWithTheirOwnCopyAndTheWriter(): void
    {
        $this->assertSame(
            ['boss@example.com'],
            TicketCc::outgoing(['boss@example.com', 'watcher@example.com', 'writer@example.com'], ['jordan@example.com', 'Watcher@example.com'], ['writer@example.com']),
        );
    }

    public function testOnlyRequesterTemplatesWithoutRatingLinksCopyTheList(): void
    {
        $tpl = ['recipient' => 'Requester', 'subject' => 'Update on {{ticket.id}}', 'body' => '{{message}}'];

        $this->assertTrue(TicketCc::templateCopiesCc($tpl, 'Public reply sent', false));
        $this->assertTrue(TicketCc::templateCopiesCc($tpl, 'Ticket created', false));
        $this->assertFalse(TicketCc::templateCopiesCc($tpl, 'Public reply sent', true), 'an explicit recipient list (escalation)');
        $this->assertFalse(TicketCc::templateCopiesCc(['recipient' => 'Agent'] + $tpl, 'Ticket assigned', false));
        $this->assertFalse(TicketCc::templateCopiesCc(['recipient' => 'Group'] + $tpl, '80% of SLA', false));
        $this->assertFalse(TicketCc::templateCopiesCc($tpl, 'Status → Resolved', false), 'the resolution email mints the rating token');
        $this->assertFalse(TicketCc::templateCopiesCc(['body' => 'Rate us: {{rate_links}}'] + $tpl, 'Request approved', false));
        $this->assertFalse(TicketCc::templateCopiesCc(['subject' => 'Rate {{rate_url}}'] + $tpl, 'Request approved', false));
    }

    public function testGraphRecipientsAreRead(): void
    {
        $this->assertSame(
            ['a@example.com', 'b@example.com'],
            GraphMail::recipientAddresses([
                ['emailAddress' => ['name' => 'A', 'address' => 'a@example.com']],
                ['emailAddress' => ['name' => 'No address']],
                'junk',
                ['emailAddress' => ['address' => ' b@example.com ']],
            ]),
        );
        $this->assertSame([], GraphMail::recipientAddresses(null));
    }
}
