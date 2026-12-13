<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\GraphToken;
use App\Libraries\Mailer;
use App\Libraries\Settings;
use App\Libraries\TicketIntake;
use Config\Email;
use Tests\Support\ApiRequests;
use Tests\Support\FeatureTestCase;

/**
 * Sending mail and message size, after the December 2026 security audit:
 *  - the resolution email's rating links go to the requester only, never to a watcher (SEC-007);
 *  - word-wrap is off and message bodies have a size limit everywhere (SEC-006).
 *
 * Fixtures (TicketHubSeeder): Devin id 2 Agent; Jordan id 7 Requester (INC-2097).
 *
 * @internal
 */
final class AuditMailTest extends FeatureTestCase
{
    use ApiRequests;

    /**
     * @var list<array{url: string, headers: array, json: array}>
     */
    private array $graphCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('automations')->where('active', 1)->update(['active' => 0]);
        Settings::saveMany([
            'mail_from_email' => 'desk@tickethub.co', 'mail_enabled' => '1', 'mail_transport' => 'graph', 'mail_host' => '',
            'azure_tenant_id' => '11111111-2222-3333-4444-555555555555', 'azure_client_id' => 'client-id', 'azure_client_secret' => 'client-secret',
        ]);
        Settings::flush();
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

    private function bodyTo(string $address): string
    {
        foreach ($this->graphCalls as $c) {
            if (($c['json']['message']['toRecipients'][0]['emailAddress']['address'] ?? '') === $address) {
                return (string) ($c['json']['message']['body']['content'] ?? '');
            }
        }
        $this->fail('No mail to ' . $address);
    }

    public function testRatingLinksGoToTheRequesterOnly(): void
    {
        $this->db->table('tickets')->where('code', 'INC-2097')->update(['status' => 'Resolved', 'csat_score' => null, 'csat_token' => null, 'resolved_at' => date('Y-m-d H:i:s')]);
        $t = $this->db->table('tickets')->where('code', 'INC-2097')->get()->getRowArray();
        $this->db->table('ticket_watchers')->insert(['ticket_id' => $t['id'], 'user_id' => 2]);
        $requester = $this->userByEmail('jordan.whitfield@tickethub.co');

        Mailer::sendTemplate('Status → Resolved', $t, $requester, null);

        $token = (string) $this->db->table('tickets')->where('id', $t['id'])->get()->getRow()->csat_token;
        $this->assertNotSame('', $token);
        $this->assertStringContainsString('portal/rate/' . $token, $this->bodyTo('jordan.whitfield@tickethub.co'));
        $this->assertStringNotContainsString($token, $this->bodyTo('devin.park@tickethub.co'), "a watcher can't rate in the requester's name");
    }

    public function testWordWrapIsOff(): void
    {
        $this->assertFalse((new Email())->wordWrap);
    }

    public function testOverlongBodiesAreRefused(): void
    {
        $long = str_repeat('a', TicketIntake::BODY_MAX_BYTES + 1);

        $this->postForm('app/tickets/INC-2097/message', ['body' => $long, 'kind' => 'note'], $this->sessionFor(1))->assertRedirect();
        $this->assertSame(0, $this->db->table('ticket_messages')->where('body', $long)->countAllResults());

        $this->postForm('portal/tickets/INC-2097/reply', ['body' => $long], $this->sessionFor(7))->assertRedirect();
        $this->assertSame(0, $this->db->table('ticket_messages')->where('body', $long)->countAllResults());

        $token = $this->token(1);
        $this->apiJson($token)->post('api/tickets/INC-2097/reply', ['body' => $long])->assertStatus(422);
        $this->apiJson($token)->post('api/tickets', ['subject' => 'Big', 'body' => $long])->assertStatus(422);
    }

    public function testEmailBodiesAreShortenedNotLost(): void
    {
        $r = (new TicketIntake())->inboundEmail('jordan.whitfield@tickethub.co', 'Huge log', str_repeat("line of log text\n", 10000));

        $this->assertSame('created', $r['action']);
        $t    = $this->db->table('tickets')->where('code', $r['ticket'])->get()->getRowArray();
        $body = (string) $this->db->table('ticket_messages')->where('ticket_id', $t['id'])->where('kind', 'description')->get()->getRow()->body;
        $this->assertLessThanOrEqual(TicketIntake::BODY_MAX_BYTES, strlen($body));
        $this->assertStringEndsWith('[… message shortened]', $body);
    }
}
