<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\GraphToken;
use App\Libraries\ImapMail;
use App\Libraries\Mailer;
use App\Libraries\Settings;
use App\Libraries\TicketCc;
use App\Libraries\TicketIntake;
use Tests\Support\ApiRequests;
use Tests\Support\FeatureTestCase;

/**
 * Cc on tickets: filled from a new ticket's email, a Cc'd address may reply
 * by email, agents add and remove addresses, public replies are copied, and
 * the API reads and writes the list.
 *
 * Fixtures (TicketHubSeeder): Maya id 1 Administrator; Devin id 2 Agent;
 * Jordan id 7 Requester (INC-2097, assigned to Aisha, group 4).
 *
 * @internal
 */
final class TicketCcTest extends FeatureTestCase
{
    use ApiRequests;

    private const REQUESTER = 'jordan.whitfield@tickethub.co';

    /**
     * The receiving server's verdict for mail from tickethub.co: Cc is only copied from verified mail.
     */
    private const VERIFIED = ['Authentication-Results' => 'mx.test; dmarc=pass header.from=tickethub.co'];

    /**
     * @var list<array{url: string, headers: array, json: array}>
     */
    private array $graphCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Seeded automations would add their own edits and mail.
        $this->db->table('automations')->where('active', 1)->update(['active' => 0]);
        Settings::saveMany([
            'mail_from_email'        => 'desk@tickethub.co', 'imap_username' => 'imap-desk@tickethub.co',
            'inbound_unknown_policy' => 'create',
        ]);
        $this->graphCalls = [];
        GraphToken::flush();
        GraphToken::$fetcher = static fn (): array => ['status' => 200, 'body' => json_encode(['access_token' => 'tok', 'expires_in' => 3600])];
        Mailer::$graphSender = function (string $url, array $headers, string $json): array {
            $this->graphCalls[] = ['url' => $url, 'headers' => $headers, 'json' => json_decode($json, true)];

            return ['status' => 202, 'body' => ''];
        };
    }

    protected function tearDown(): void
    {
        GraphToken::$fetcher = null;
        Mailer::$graphSender = null;
        GraphToken::flush();
        parent::tearDown();
    }

    private function mailOn(): void
    {
        Settings::saveMany([
            'mail_enabled'    => '1', 'mail_transport' => 'graph', 'mail_host' => '',
            'azure_tenant_id' => '11111111-2222-3333-4444-555555555555', 'azure_client_id' => 'client-id', 'azure_client_secret' => 'client-secret',
        ]);
        Settings::flush();
    }

    private function ticket(string $code): array
    {
        $t = $this->db->table('tickets')->where('code', $code)->get()->getRowArray();
        $this->assertNotNull($t, 'No ticket ' . $code);

        return $t;
    }

    /**
     * Graph sendMail calls addressed to this recipient.
     */
    private function mailsTo(string $address): array
    {
        return array_values(array_filter($this->graphCalls, static fn ($c) => ($c['json']['message']['toRecipients'][0]['emailAddress']['address'] ?? '') === $address));
    }

    private static function ccOf(array $call): array
    {
        return array_map(static fn ($r) => $r['emailAddress']['address'], $call['json']['message']['ccRecipients'] ?? []);
    }

    // ---------------------------------------------------------- intake

    public function testANewTicketByEmailCopiesItsOtherRecipients(): void
    {
        $r = (new TicketIntake())->inboundEmail(self::REQUESTER, 'Laptop will not boot', 'It just beeps.', [], [
            'message_id' => '<cc-new-1@example.com>',
            'headers'    => self::VERIFIED,
            'to'         => ['TicketHub Desk <desk@tickethub.co>', 'Boss@Example.com'],
            'cc'         => '"Doe, Jo" <jo@example.com>, maya.ortiz@tickethub.co, jordan.whitfield@tickethub.co, imap-desk@tickethub.co, not-an-address, JO@example.com',
        ]);

        $this->assertTrue($r['ok']);
        $this->assertSame('created', $r['action']);
        $t = $this->ticket($r['ticket']);
        $this->assertSame(
            ['boss@example.com', 'jo@example.com'],
            TicketCc::emails((int) $t['id']),
            'desk addresses, staff, the requester, junk and duplicates are left out',
        );
        $this->assertSame(1, $this->db->table('ticket_messages')->where('ticket_id', $t['id'])->where('kind', 'system')
            ->where('body', 'Copied (Cc): boss@example.com, jo@example.com')->countAllResults());
    }

    public function testTheWebhookAcceptsACcList(): void
    {
        Settings::saveMany(['inbound_email_enabled' => '1', 'inbound_email_secret' => 'hook-secret-123', 'inbound_trusted_authserv' => 'mx.test']);
        Settings::flush();

        $result = $this->withHeaders(['X-Inbound-Secret' => 'hook-secret-123', 'Content-Type' => 'application/json'])
            ->withBody(json_encode([
                'from' => self::REQUESTER, 'subject' => 'Webhook with Cc', 'text' => 'Hello.', 'headers' => self::VERIFIED,
                'to'   => ['desk@tickethub.co'], 'cc' => ['Boss <boss@example.com>', 42, 'devin.park@tickethub.co'],
            ]))
            ->post('api/inbound-email');

        $result->assertStatus(200);
        $code = json_decode((string) $result->response()->getBody(), true)['ticket'] ?? null;
        $this->assertNotNull($code);
        $this->assertSame(['boss@example.com'], TicketCc::emails((int) $this->ticket($code)['id']));
    }

    public function testImapPassesToAndCcHeaders(): void
    {
        Settings::set('imap_trusted_authserv', 'mx.test');
        $raw = str_replace("\n", "\r\n", "Authentication-Results: mx.test; dmarc=pass header.from=tickethub.co\nFrom: Jordan Whitfield <jordan.whitfield@tickethub.co>\nTo: Desk <desk@tickethub.co>, Partner <partner@outside.example>\n"
            . "Cc: \"Boss, The\" <boss@example.com>,\n devin.park@tickethub.co\nSubject: IMAP with Cc\nMessage-ID: <imap-cc-1@example.com>\n\nHello.");

        $line = ImapMail::ingest(new TicketIntake(), $raw);

        $this->assertMatchesRegularExpression('/^(INC|SR)-\d+ created/', $line);
        $t = $this->db->table('tickets')->where('subject', 'IMAP with Cc')->get()->getRowArray();
        $this->assertSame(['partner@outside.example', 'boss@example.com'], TicketCc::emails((int) $t['id']));
    }

    public function testAnAutoReplyCopiesNobody(): void
    {
        $r = (new TicketIntake())->inboundEmail(self::REQUESTER, 'Weekly digest', 'News.', [], [
            'headers' => ['Precedence' => 'bulk'], 'cc' => ['boss@example.com'],
        ]);

        $this->assertSame('ignored', $r['action']);
        $this->assertSame(0, $this->db->table('ticket_cc')->countAllResults());
    }

    public function testACcdAddressMayReplyByEmailButCannotGrowTheList(): void
    {
        $intake = new TicketIntake();
        $first  = $intake->inboundEmail(self::REQUESTER, 'VPN drops hourly', 'Every hour.', [], ['cc' => ['partner@outside.example'], 'headers' => self::VERIFIED]);
        $t      = $this->ticket($first['ticket']);

        $reply = $intake->inboundEmail('Pat Partner <partner@outside.example>', 'Re: [' . $t['code'] . '] VPN drops hourly', 'Same for me.', [], [
            'message_id' => '<cc-reply-1@outside.example>',
            'cc'         => ['newcomer@outside.example'],
        ]);

        $this->assertSame(['ok' => true, 'ticket' => $t['code'], 'action' => 'replied', 'reason' => ''], $reply);
        $partner = $this->db->table('users')->where('email', 'partner@outside.example')->get()->getRowArray();
        $this->assertNotNull($partner, 'the unknown-sender policy (create) made them an account');
        $msg = $this->db->table('ticket_messages')->where('ticket_id', $t['id'])->where('kind', 'reply')->get()->getRowArray();
        $this->assertSame((int) $partner['id'], (int) $msg['user_id']);
        $this->assertSame(['partner@outside.example'], TicketCc::emails((int) $t['id']), 'a reply never adds to the list');
        $this->assertSame((int) $partner['id'], (int) $this->db->table('ticket_cc')->where('ticket_id', $t['id'])->get()->getRow()->user_id);
    }

    public function testAStrangerReferencingTheTicketGetsANewOne(): void
    {
        $intake = new TicketIntake();
        $t      = $this->ticket($intake->inboundEmail(self::REQUESTER, 'Printer jams', 'Jams.', [], ['cc' => ['partner@outside.example']])['ticket']);

        $r = $intake->inboundEmail('stranger@elsewhere.example', 'Re: ' . $t['code'], 'Let me in.', [], []);

        $this->assertSame('created', $r['action']);
        $this->assertNotSame($t['code'], $r['ticket']);
        $this->assertSame(0, $this->db->table('ticket_messages')->where('ticket_id', $t['id'])->where('kind', 'reply')->countAllResults());
    }

    public function testACcdStrangerIsStillDroppedWhenThePolicySaysSo(): void
    {
        $intake = new TicketIntake();
        $t      = $this->ticket($intake->inboundEmail(self::REQUESTER, 'Desk phone dead', 'Dead.', [], ['cc' => ['partner@outside.example']])['ticket']);
        Settings::set('inbound_unknown_policy', 'drop');
        Settings::flush();

        $r = $intake->inboundEmail('partner@outside.example', 'Re: ' . $t['code'], 'Mine too.', [], []);

        $this->assertSame('skipped', $r['action']);
        $this->assertSame(0, $this->db->table('ticket_messages')->where('ticket_id', $t['id'])->where('kind', 'reply')->countAllResults());
    }

    // ---------------------------------------------------------- agent UI

    public function testAnAgentAddsAndRemovesAddresses(): void
    {
        $t = $this->ticket('INC-2097');

        $this->postForm('app/tickets/INC-2097/cc', ['email' => 'Boss@Example.com, not-valid, maya.ortiz@tickethub.co'], $this->sessionFor(1))
            ->assertRedirectTo('/app/tickets/INC-2097');

        $this->assertSame(['boss@example.com'], TicketCc::emails((int) $t['id']));
        $this->assertSame(1, $this->db->table('audit_log')->where('action', 'ticket.cc_added')->like('detail', 'boss@example.com')->countAllResults());
        $this->assertSame(1, $this->db->table('ticket_messages')->where('ticket_id', $t['id'])->where('kind', 'system')->like('body', 'boss@example.com added to Cc')->countAllResults());

        $this->postForm('app/tickets/INC-2097/cc/remove', ['email' => 'boss@example.com'], $this->sessionFor(1));

        $this->assertSame([], TicketCc::emails((int) $t['id']));
        $this->assertSame(1, $this->db->table('audit_log')->where('action', 'ticket.cc_removed')->countAllResults());
    }

    public function testTheListStopsAtTheLimit(): void
    {
        $t    = $this->ticket('INC-2097');
        $many = [];

        for ($i = 1; $i <= TicketCc::MAX + 2; $i++) {
            $many[] = 'p' . $i . '@example.com';
        }
        $this->postForm('app/tickets/INC-2097/cc', ['email' => implode(', ', $many)], $this->sessionFor(1));

        $this->assertCount(TicketCc::MAX, TicketCc::emails((int) $t['id']));
    }

    public function testARequesterCannotAddCc(): void
    {
        $this->postForm('app/tickets/INC-2097/cc', ['email' => 'friend@example.com'], $this->sessionFor(7));

        $this->assertSame(0, $this->db->table('ticket_cc')->countAllResults());
    }

    public function testThePortalShowsTheListReadOnly(): void
    {
        TicketCc::store((int) $this->ticket('INC-2097')['id'], ['boss@example.com']);

        $body = (string) $this->withSession($this->sessionFor(7))->get('portal/tickets/INC-2097')->response()->getBody();

        $this->assertStringContainsString('boss@example.com', $body);
        $this->assertStringNotContainsString('/cc/remove', $body);
    }

    // ---------------------------------------------------------- outgoing

    public function testAPublicReplyIsCopiedAndANoteIsNot(): void
    {
        $this->mailOn();
        TicketCc::store((int) $this->ticket('INC-2097')['id'], ['boss@example.com']);

        $this->postForm('app/tickets/INC-2097/message', ['kind' => 'reply', 'body' => 'We reset your session.'], $this->sessionFor(1));

        $toJordan = $this->mailsTo(self::REQUESTER);
        $this->assertCount(1, $toJordan);
        $this->assertSame(['boss@example.com'], self::ccOf($toJordan[0]));

        $this->graphCalls = [];
        $this->postForm('app/tickets/INC-2097/message', ['kind' => 'note', 'body' => 'Internal only.'], $this->sessionFor(1));

        foreach ($this->graphCalls as $call) {
            $this->assertNotContains('boss@example.com', self::ccOf($call));
            $this->assertNotSame('boss@example.com', $call['json']['message']['toRecipients'][0]['emailAddress']['address'] ?? '');
        }
    }

    public function testTheResolutionEmailWithItsRatingLinkIsNotCopied(): void
    {
        $this->mailOn();
        TicketCc::store((int) $this->ticket('INC-2097')['id'], ['boss@example.com']);

        $this->postForm('app/tickets/INC-2097/message', ['kind' => 'reply', 'body' => 'Fixed.', 'resolve_on_send' => '1'], $this->sessionFor(1));

        $resolved = array_values(array_filter($this->mailsTo(self::REQUESTER), static fn ($c) => str_contains((string) $c['json']['message']['subject'], 'resolved')));
        $this->assertCount(1, $resolved);
        $this->assertSame([], self::ccOf($resolved[0]));

        foreach ($this->graphCalls as $call) {
            if (in_array('boss@example.com', self::ccOf($call), true) || ($call['json']['message']['toRecipients'][0]['emailAddress']['address'] ?? '') === 'boss@example.com') {
                $this->assertStringNotContainsString('portal/rate/', (string) $call['json']['message']['body']['content']);
            }
        }
    }

    // ---------------------------------------------------------- API

    public function testTheApiReadsAndWritesTheList(): void
    {
        $admin     = $this->token(1);
        $requester = $this->token(7);

        $created = $this->apiJson($admin)->post('api/tickets', [
            'subject' => 'Badge reader offline', 'body' => 'Door 3.', 'requester_id' => 7, 'cc' => ['Boss@Example.com'],
        ]);
        $created->assertStatus(201);
        $code = $this->body($created)['code'];
        $this->assertSame(['boss@example.com'], $this->body($created)['cc']);

        $this->assertApiError($this->apiJson($requester)->post('api/tickets', ['subject' => 'x', 'body' => 'y', 'cc' => ['a@example.com']]), 403, 'Only agents can copy people on a ticket');
        $this->assertApiError($this->apiJson($admin)->patch('api/tickets/' . $code, ['cc' => ['not an address']]), 422, '"not an address" is not a valid email address');
        $this->assertApiError($this->apiJson($admin)->patch('api/tickets/' . $code, ['cc' => [self::REQUESTER]]), 422, self::REQUESTER . ' is the requester and already gets every update');
        $this->assertApiError($this->apiJson($requester)->patch('api/tickets/' . $code, ['cc' => []]), 403, 'Only agents can change tickets');

        $patched = $this->body($this->apiJson($admin)->patch('api/tickets/' . $code, ['cc' => ['a@example.com', 'b@example.com']]));
        $this->assertSame(['a@example.com', 'b@example.com'], $patched['cc']);

        $this->assertSame(['a@example.com', 'b@example.com'], $this->body($this->api($requester)->get('api/tickets/' . $code))['cc']);
        $this->assertSame([], $this->body($this->apiJson($admin)->patch('api/tickets/' . $code, ['cc' => []]))['cc']);
    }
}
