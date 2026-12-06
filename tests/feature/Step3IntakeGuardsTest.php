<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\NotificationPrefs;
use App\Libraries\SlaPolicy;
use App\Libraries\TicketIntake;
use App\Libraries\Webhooks;
use CodeIgniter\Test\TestResponse;
use ReflectionMethod;
use Tests\Support\FeatureTestCase;

/**
 * Step-3 fixes: in-app notification preferences, SLA policy priority,
 * webhook delivery claims, refused inbound attachments, and value checks on
 * ticket creation.
 *
 * Fixtures (TicketHubSeeder): Maya id 1 Administrator, Jordan id 7 Requester.
 *
 * @internal
 */
final class Step3IntakeGuardsTest extends FeatureTestCase
{
    private const ADMIN_EMAIL     = 'maya.ortiz@tickethub.co';
    private const REQUESTER_EMAIL = 'jordan.whitfield@tickethub.co';

    protected function setUp(): void
    {
        parent::setUp();
        NotificationPrefs::flush();
    }

    protected function tearDown(): void
    {
        // Preferences are cached per process; don't let this class's leak into others.
        NotificationPrefs::flush();
        parent::tearDown();
    }

    private function json(TestResponse $result): array
    {
        $decoded = json_decode($result->response()->getBody(), true);
        $this->assertIsArray($decoded, 'Response is not JSON: ' . $result->response()->getBody());

        return $decoded;
    }

    private function apiToken(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $this->db->table('api_tokens')->insert([
            'user_id' => $userId, 'name' => 'phpunit', 'token_hash' => hash('sha256', $token), 'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $token;
    }

    // ---------------------------------------------- in-app preferences

    public function testNotificationPanelHidesKindsSwitchedOffInApp(): void
    {
        $me  = (int) $this->userByEmail(self::ADMIN_EMAIL)['id'];
        $now = date('Y-m-d H:i:s');
        $this->db->table('notifications')->insertBatch([
            ['user_id' => $me, 'kind' => 'reply', 'title' => 'REPLY-ROW-XYZ', 'created_at' => $now],
            ['user_id' => $me, 'kind' => 'assigned', 'title' => 'ASSIGNED-ROW-XYZ', 'created_at' => $now],
        ]);
        NotificationPrefs::save($me, ['reply' => ['email' => 1, 'in_app' => 0], 'assigned' => ['email' => 1, 'in_app' => 1]], false);

        $body = (string) $this->withSession($this->sessionFor($me))->get('app/notifications')->response()->getBody();

        $this->assertStringContainsString('ASSIGNED-ROW-XYZ', $body);
        $this->assertStringNotContainsString('REPLY-ROW-XYZ', $body);
    }

    // ---------------------------------------------- SLA policy priority

    public function testPolicyWithAnExplicitPriorityApplies(): void
    {
        $this->db->table('slas')->insert([
            'name'  => 'Gold', 'priority' => 'Urgent', 'first_response' => '5 minutes', 'resolution' => '1 hour',
            'hours' => '24×7', 'escalation' => 'None', 'active' => 1,
        ]);

        $this->assertSame('Gold', SlaPolicy::forPriority('Urgent')['name']);
        // Seeded policies have no priority (seeded after the migration) and keep matching by name.
        $this->assertSame('Priority 2 — High', SlaPolicy::forPriority('High')['name']);
    }

    // ---------------------------------------------- webhook claims

    public function testOnlyOneRunCanClaimADueDelivery(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('webhook_endpoints')->insert([
            'name' => 'test', 'url' => 'https://example.invalid/hook', 'secret' => 's', 'events' => '["*"]', 'active' => 1, 'created_at' => $now,
        ]);
        $this->db->table('webhook_deliveries')->insert([
            'endpoint_id' => (int) $this->db->insertID(), 'event' => 'ticket.created', 'payload' => '{}',
            'attempts'    => 0, 'next_attempt_at' => date('Y-m-d H:i:s', time() - 5), 'created_at' => $now,
        ]);
        $id  = (int) $this->db->insertID();
        $row = $this->db->table('webhook_deliveries')->where('id', $id)->get()->getRowArray();

        $claim = new ReflectionMethod(Webhooks::class, 'claim');
        $this->assertTrue($claim->invoke(null, $row), 'first run claims it');
        $this->assertFalse($claim->invoke(null, $row), 'an overlapping run that read the same row must not');

        $leased = $this->db->table('webhook_deliveries')->where('id', $id)->get()->getRowArray();
        $this->assertGreaterThan($now, $leased['next_attempt_at'], 'leased into the future, so it is not due for anyone else');
        $this->assertLessThanOrEqual(date('Y-m-d H:i:s', time() + Webhooks::LEASE + 5), $leased['next_attempt_at'], 'the lease expires, so a crashed run does not strand it');
    }

    // ---------------------------------------------- inbound attachments

    public function testRefusedInboundAttachmentLeavesASystemNote(): void
    {
        $result = (new TicketIntake())->inboundEmail(
            self::REQUESTER_EMAIL,
            'Installer will not run',
            'See attached.',
            static fn () => array_values(array_filter([
                TicketIntake::storeRawAttachment('setup.exe', 'MZ'),
                TicketIntake::storeRawAttachment('notes.txt', 'hello'),
            ])),
        );
        $this->assertTrue($result['ok'], $result['reason']);

        $t     = $this->db->table('tickets')->where('code', $result['ticket'])->get()->getRowArray();
        $notes = array_column($this->db->table('ticket_messages')->where('ticket_id', $t['id'])->where('kind', 'system')->get()->getResultArray(), 'body');
        $this->assertContains("1 attachment wasn't kept: setup.exe (file type not allowed)", $notes);

        $desc = $this->db->table('ticket_messages')->where('ticket_id', $t['id'])->where('kind', 'description')->get()->getRowArray();
        $this->assertSame(['notes.txt'], array_column(json_decode($desc['attachments'], true), 'n'));
    }

    // ---------------------------------------------- creation value checks

    public function testNewTicketFormRejectsAnUnknownPriority(): void
    {
        $before = $this->db->table('tickets')->countAllResults();

        $result = $this->postForm('app/tickets', [
            'subject'  => 'Bad priority', 'body' => 'x', 'requester_id' => 7,
            'priority' => 'Critical', 'type' => 'Incident', 'category' => 'Software', 'source' => 'Phone',
        ], $this->sessionFor(1));

        $result->assertRedirect();
        $this->assertSame($before, $this->db->table('tickets')->countAllResults());
        $result->assertSessionHas('toast', ['msg' => 'Priority must be one of Urgent, High, Medium, Low', 'kind' => 'warn']);
    }

    public function testNewTicketFormStillDefaultsOmittedFields(): void
    {
        $this->postForm('app/tickets', ['subject' => 'Defaults please', 'body' => 'x', 'requester_id' => 7], $this->sessionFor(1))->assertRedirect();

        $t = $this->db->table('tickets')->where('subject', 'Defaults please')->get()->getRowArray();
        $this->assertNotNull($t);
        $this->assertSame(['Incident', 'Software', 'Portal'], [$t['type'], $t['category'], $t['source']]);
    }

    public function testApiRejectsAnUnknownCategoryWith422(): void
    {
        $token  = $this->apiToken((int) $this->userByEmail(self::ADMIN_EMAIL)['id']);
        $result = $this->withHeaders(['Authorization' => 'Bearer ' . $token])->withBodyFormat('json')
            ->post('api/tickets', ['subject' => 'Bad category', 'body' => 'x', 'category' => 'Plumbing']);

        $result->assertStatus(422);
        $this->assertStringStartsWith('category must be one of', $this->json($result)['error']);
        $this->assertSame(0, $this->db->table('tickets')->where('subject', 'Bad category')->countAllResults());
    }
}
