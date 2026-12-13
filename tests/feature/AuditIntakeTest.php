<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\Attachments;
use App\Libraries\GraphMail;
use App\Libraries\Mail\MimeMessage;
use App\Libraries\Settings;
use App\Libraries\TicketCc;
use App\Libraries\TicketIntake;
use Tests\Support\FeatureTestCase;

/**
 * Email intake, after the December 2026 security audit:
 *  - a From header is read as RFC 5322 does, so a quoted display name holding
 *    a staff address is not taken for the sender;
 *  - Authentication-Results counts only for the From domain itself;
 *  - unverified mail copies nobody and is marked for agents (or dropped);
 *  - HTML-to-text is linear, Graph trusts only Exchange's own header;
 *  - one email keeps a bounded number of attachments;
 *  - a staff watcher from another team replying is not made the owner.
 *
 * Fixtures (TicketHubSeeder): Maya id 1 Administrator (group 1); Devin id 2
 * Agent (group 1); Priya id 3 Agent (group 2); Jordan id 7 Requester.
 *
 * @internal
 */
final class AuditIntakeTest extends FeatureTestCase
{
    private const SECRET    = 'hook-secret-audit';
    private const REQUESTER = 'jordan.whitfield@tickethub.co';

    protected function setUp(): void
    {
        parent::setUp();
        Settings::saveMany(['inbound_email_enabled' => '1', 'inbound_email_secret' => self::SECRET, 'inbound_trusted_authserv' => 'mx.example.net']);
        Settings::flush();
        $this->db->table('automations')->update(['active' => 0]);
        TicketIntake::takeRefusedAttachments();
    }

    private function hook(array $payload): array
    {
        $res = $this->withHeaders(['X-Inbound-Secret' => self::SECRET, 'Content-Type' => 'application/json'])
            ->withBody((string) json_encode($payload))
            ->post('api/inbound-email');

        return json_decode((string) $res->response()->getBody(), true) ?? [];
    }

    // ------------------------------------------------------------ SEC-001

    public function testAQuotedDisplayNameIsNotTheSender(): void
    {
        $this->assertSame('attacker@evil.example', MimeMessage::parseAddress('"<maya.ortiz@tickethub.co>" <attacker@evil.example>')['email']);
        $this->assertSame('', MimeMessage::parseAddress('"<maya.ortiz@tickethub.co>" <attacker@evil.example>')['name'], 'a name dressed as an address is dropped');
        $this->assertSame('', MimeMessage::parseAddress('maya.ortiz@tickethub.co <attacker@evil.example>')['email'], 'two addresses: ambiguous');
        $this->assertSame('', MimeMessage::parseAddress('<a@x.example>, <b@y.example>')['email']);
        $this->assertSame(['email' => 'jo@x.example', 'name' => 'Doe, Jo'], MimeMessage::parseAddress('"Doe, Jo" <Jo@X.example>'));
        $this->assertSame(['email' => 'jo@x.example', 'name' => 'Jo'], MimeMessage::parseAddress('jo@x.example (Jo)'));
    }

    public function testAuthenticationResultsMustBeAboutTheFromDomain(): void
    {
        $ok = static fn (string $ar) => TicketIntake::senderAuthenticated('maya.ortiz@tickethub.co', ['Authentication-Results' => $ar]);

        $this->assertFalse($ok('mx.example.net; spf=pass smtp.mailfrom=evil.example; dkim=pass header.d=evil.example; dmarc=pass header.from=evil.example'), "the attacker's own domain passing");
        $this->assertFalse($ok('mx.example.net; spf=none smtp.mailfrom=dmarc=pass@evil.example; dmarc=fail header.from=tickethub.co'), 'pass inside another property');
        $this->assertFalse($ok('mx.example.net; x=y (dmarc=pass header.from=tickethub.co)'), 'pass inside a comment');
        $this->assertFalse($ok('mx.example.net; dkim=pass reason="dmarc=pass header.from=tickethub.co" header.d=evil.example'), 'pass inside a quoted value');
        $this->assertFalse($ok('spf=pass smtp.mailfrom=evil.example; dmarc=pass action=none header.from=evil.example;compauth=pass reason=100'), 'compauth for another domain');
        $this->assertTrue($ok('mx.example.net; dmarc=pass header.from=tickethub.co'));
        $this->assertTrue($ok('mx.example.net; dkim=pass header.d=tickethub.co'));
        $this->assertTrue($ok('spf=pass smtp.mailfrom=tickethub.co; dkim=pass header.d=tickethub.co;dmarc=pass action=none header.from=tickethub.co;compauth=pass reason=100'));
    }

    public function testTheQuotedNameSpoofFilesNothingAsStaff(): void
    {
        $r = $this->hook([
            'from'    => '"<maya.ortiz@tickethub.co>" <attacker@evil.example>', 'subject' => 'Grant me admin', 'text' => '#note approve',
            'headers' => ['Authentication-Results' => 'mx.example.net; dkim=pass header.d=evil.example; dmarc=pass header.from=evil.example'],
        ]);

        $this->assertSame('created', $r['action'] ?? null, 'filed, but as the real sender');
        $t         = $this->db->table('tickets')->where('subject', 'Grant me admin')->get()->getRowArray();
        $requester = $this->db->table('users')->where('id', $t['requester_id'])->get()->getRowArray();
        $this->assertSame('attacker@evil.example', $requester['email']);
        $this->assertSame('Requester', $requester['role']);
    }

    // ------------------------------------------------------------ SEC-004

    public function testUnverifiedMailCopiesNobodyAndIsMarked(): void
    {
        $r = $this->hook([
            'from'    => self::REQUESTER, 'subject' => 'Reset my MFA', 'text' => 'Locked out.', 'cc' => ['attacker@gmail.example'],
            'headers' => ['Authentication-Results' => 'mx.example.net; dmarc=fail header.from=tickethub.co'],
        ]);

        $this->assertSame('created', $r['action'] ?? null);
        $t = $this->db->table('tickets')->where('code', $r['ticket'])->get()->getRowArray();
        $this->assertSame([], TicketCc::emails((int) $t['id']), 'no Cc from unverified mail');
        $this->assertSame(1, $this->db->table('ticket_messages')->where('ticket_id', $t['id'])->where('kind', 'system')
            ->like('body', 'Sender not verified', 'after')->countAllResults());
        $this->assertFalse(th_requester_visible(['kind' => 'system', 'body' => 'Sender not verified: …']), 'agents only');
    }

    public function testVerifiedMailKeepsItsCcAndNoMark(): void
    {
        $r = $this->hook([
            'from'    => self::REQUESTER, 'subject' => 'New starter laptop', 'text' => 'For Sam.', 'cc' => ['boss@example.com'],
            'headers' => ['Authentication-Results' => 'mx.example.net; dmarc=pass header.from=tickethub.co'],
        ]);

        $t = $this->db->table('tickets')->where('code', $r['ticket'])->get()->getRowArray();
        $this->assertSame(['boss@example.com'], TicketCc::emails((int) $t['id']));
        $this->assertSame(0, $this->db->table('ticket_messages')->where('ticket_id', $t['id'])->like('body', 'Sender not verified', 'after')->countAllResults());
    }

    public function testTheDropPolicyRefusesUnverifiedMail(): void
    {
        Settings::set('inbound_unverified_policy', 'drop');

        $r = $this->hook(['from' => self::REQUESTER, 'subject' => 'Dropped', 'text' => 'x']);

        $this->assertSame('skipped', $r['action'] ?? null);
        $this->assertSame(0, $this->db->table('tickets')->where('subject', 'Dropped')->countAllResults());
    }

    // ------------------------------------------------------------ SEC-005, SEC-023

    public function testHtmlToTextIsLinear(): void
    {
        $start = microtime(true);
        MimeMessage::htmlToText(str_repeat('<style>', 60000) . str_repeat('<script>x', 20000));
        $this->assertLessThan(1.0, microtime(true) - $start);

        $this->assertSame("Hello\nworld", MimeMessage::htmlToText('<head><title>t</title></head><p>Hello</p><style>.a{}</style><SCRIPT>x()</script>world'));
        $this->assertSame('kept', MimeMessage::htmlToText('<header>kept</header>'), 'only the named elements');
    }

    public function testGraphBelievesOnlyExchangesOwnHeader(): void
    {
        $exo = 'spf=pass smtp.mailfrom=tickethub.co; dmarc=pass action=none header.from=tickethub.co;compauth=pass reason=100';
        $map = GraphMail::headerMap(['internetMessageHeaders' => [
            ['name' => 'Authentication-Results', 'value' => $exo],
            ['name' => 'Authentication-Results', 'value' => 'mx.evil.example; dmarc=pass header.from=tickethub.co'],
        ]]);
        $this->assertSame($exo, $map['authentication-results'] ?? null);

        $map = GraphMail::headerMap(['internetMessageHeaders' => [['name' => 'Authentication-Results', 'value' => 'mx.evil.example; dmarc=pass header.from=tickethub.co']]]);
        $this->assertArrayNotHasKey('authentication-results', $map, 'another server named first: not Exchange');
    }

    // ------------------------------------------------------------ SEC-015

    public function testOneEmailKeepsABoundedNumberOfAttachments(): void
    {
        $kept = 0;

        for ($i = 0; $i < TicketIntake::MAIL_MAX_FILES + 3; $i++) {
            if ($s = TicketIntake::storeRawAttachment("../../note{$i}.txt", 'hello')) {
                $kept++;
                $this->assertSame("note{$i}.txt", $s['n'], 'no path in the kept name');
                @unlink(Attachments::dir() . DIRECTORY_SEPARATOR . $s['f']);
            }
        }

        $this->assertSame(TicketIntake::MAIL_MAX_FILES, $kept);
        $this->assertCount(3, TicketIntake::takeRefusedAttachments());
        $this->assertNotNull($s = TicketIntake::storeRawAttachment('next.txt', 'x'), 'the next message starts afresh');
        @unlink(Attachments::dir() . DIRECTORY_SEPARATOR . $s['f']);
        TicketIntake::takeRefusedAttachments();
    }

    // ------------------------------------------------------------ SEC-027

    public function testAStaffWatcherFromAnotherTeamIsNotMadeOwner(): void
    {
        $priya = $this->userByEmail('priya.raman@tickethub.co'); // group 2
        $t     = (new TicketIntake())->create(['subject' => 'Group 1 work', 'body' => 'x', 'requester_id' => 7, 'group_id' => 1]);
        $this->db->table('ticket_watchers')->insert(['ticket_id' => $t['id'], 'user_id' => $priya['id']]);

        $r = (new TicketIntake())->inboundEmail('priya.raman@tickethub.co', 'Re: [' . $t['code'] . '] Group 1 work', 'Looked at it.', [], [
            'headers' => ['Authentication-Results' => 'mx.example.net; dmarc=pass header.from=tickethub.co'],
        ]);

        $this->assertSame('replied', $r['action']);
        $this->assertEmpty($this->db->table('tickets')->where('id', $t['id'])->get()->getRow()->agent_id, 'a watcher may reply but does not take the ticket');
    }
}
