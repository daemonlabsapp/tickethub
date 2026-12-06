<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\AutomationEngine;
use App\Libraries\Settings;
use App\Libraries\TicketIntake;
use App\Libraries\Webhooks;
use CodeIgniter\Test\TestResponse;
use DateTimeImmutable;
use ReflectionMethod;
use Tests\Support\FeatureTestCase;

/**
 * Outbound webhooks (App\Libraries\Webhooks, Admin → Webhooks).
 *
 * Delivery goes through th_outbound_post(), which uses cURL directly and has
 * no injection point, so a successful 2xx delivery and the exact
 * X-TicketHub-Signature header cannot be observed without a real HTTP
 * server. Every endpoint here points at an address the outbound guard
 * refuses (10.0.0.1 — private), so each attempt fails at once and
 * deterministically, without the network; that exercises the queue, the
 * payload, the retry schedule, the failure streak and the guard itself.
 *
 * The delivery lease (claim()) has its own test in Step3IntakeGuardsTest;
 * the retry-side consequences of a lease are covered here.
 *
 * @internal
 */
final class WebhooksTest extends FeatureTestCase
{
    private const BLOCKED_URL = 'https://10.0.0.1/tickethub';

    /**
     * Keys of data.ticket, in order — the contract receivers code against.
     */
    private const TICKET_KEYS = [
        'code', 'subject', 'status', 'priority', 'type', 'category', 'source', 'group', 'agent',
        'requester', 'tags', 'escalated', 'created_at', 'updated_at', 'resolved_at', 'url',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // Seeded automations would add their own changes to the tickets raised here.
        $this->db->table('automations')->where('active', 1)->update(['active' => 0]);
    }

    // ------------------------------------------------------------ helpers

    private function endpoint(array $events = ['*'], array $over = []): int
    {
        $this->db->table('webhook_endpoints')->insert($over + [
            'name'   => 'Receiver ' . bin2hex(random_bytes(3)), 'url' => self::BLOCKED_URL, 'secret' => 'whsec-test-secret',
            'events' => json_encode($events), 'active' => 1, 'failures' => 0, 'created_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function deliveries(int $endpointId): array
    {
        return $this->db->table('webhook_deliveries')->where('endpoint_id', $endpointId)->orderBy('id')->get()->getResultArray();
    }

    private function delivery(int $id): array
    {
        return $this->db->table('webhook_deliveries')->where('id', $id)->get()->getRowArray();
    }

    private function endpointRow(int $id): array
    {
        return $this->db->table('webhook_endpoints')->where('id', $id)->get()->getRowArray();
    }

    private function raise(string $subject): array
    {
        return (new TicketIntake(1))->create([
            'subject'  => $subject, 'body' => 'Raised by WebhooksTest.', 'requester_id' => 7, 'group_id' => 1,
            'priority' => 'High', 'type' => 'Incident', 'category' => 'Hardware', 'source' => 'Phone',
        ]);
    }

    /**
     * Make a delivery due now, as if its backoff had elapsed.
     */
    private function makeDue(int $deliveryId): void
    {
        $this->db->table('webhook_deliveries')->where('id', $deliveryId)->update(['next_attempt_at' => date('Y-m-d H:i:s', time() - 1)]);
    }

    /**
     * next_attempt_at is $seconds from now, give or take a slow test run.
     */
    private function assertScheduledIn(int $seconds, ?string $at, string $message = ''): void
    {
        $this->assertNotNull($at, $message ?: 'a retry is scheduled');
        $delta = strtotime($at) - time();
        $this->assertGreaterThanOrEqual($seconds - 10, $delta, $message);
        $this->assertLessThanOrEqual($seconds + 2, $delta, $message);
    }

    private function apiToken(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $this->db->table('api_tokens')->insert([
            'user_id' => $userId, 'name' => 'phpunit', 'token_hash' => hash('sha256', $token), 'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $token;
    }

    // ------------------------------------------------------ payload shape

    public function testTicketCreatedDeliveryCarriesTheDocumentedEnvelopeAndTicket(): void
    {
        $ep = $this->endpoint(['ticket.created']);

        $t = $this->raise('Docking station has no video');

        $rows = $this->deliveries($ep);
        $this->assertCount(1, $rows);
        $this->assertSame('ticket.created', $rows[0]['event']);

        $body = json_decode($rows[0]['payload'], true);
        $this->assertSame(['event', 'occurred_at', 'data'], array_keys($body));
        $this->assertSame('ticket.created', $body['event']);
        $this->assertNotFalse(DateTimeImmutable::createFromFormat(DATE_ATOM, $body['occurred_at']), 'occurred_at is ISO 8601');
        $this->assertSame(['ticket'], array_keys($body['data']));

        $ticket = $body['data']['ticket'];
        $this->assertSame(self::TICKET_KEYS, array_keys($ticket));
        $this->assertSame($t['code'], $ticket['code']);
        $this->assertSame('Docking station has no video', $ticket['subject']);
        $this->assertSame('New', $ticket['status']);
        $this->assertSame('High', $ticket['priority']);
        $this->assertSame('Service Desk', $ticket['group']);
        $this->assertNull($ticket['agent']);
        $this->assertSame(['name' => 'Jordan Whitfield', 'email' => 'jordan.whitfield@tickethub.co'], $ticket['requester']);
        $this->assertSame([], $ticket['tags']);
        $this->assertFalse($ticket['escalated']);
        $this->assertNull($ticket['resolved_at']);
        $this->assertStringEndsWith('app/tickets/' . $t['code'], $ticket['url']);
        // The description and anything internal never leave the building.
        $this->assertStringNotContainsString('Raised by WebhooksTest', $rows[0]['payload']);
    }

    public function testEndpointsOnlyReceiveEventsTheySubscribedTo(): void
    {
        $resolvedOnly = $this->endpoint(['ticket.resolved']);
        $everything   = $this->endpoint(['*']);
        $switchedOff  = $this->endpoint(['*'], ['active' => 0]);

        $this->raise('Phone will not charge');

        $this->assertCount(0, $this->deliveries($resolvedOnly));
        $this->assertSame(['ticket.created'], array_column($this->deliveries($everything), 'event'));
        $this->assertCount(0, $this->deliveries($switchedOff));
    }

    public function testResolvingThroughTheApiSendsUpdatedAndResolvedOnce(): void
    {
        $ep    = $this->endpoint(['*']);
        $token = $this->apiToken(1);

        $this->withHeaders(['Authorization' => 'Bearer ' . $token])->withBodyFormat('json')
            ->patch('api/tickets/INC-2098', ['status' => 'Resolved'])->assertStatus(200);

        $events = array_column($this->deliveries($ep), 'event');
        sort($events);
        $this->assertSame(['ticket.resolved', 'ticket.updated'], $events);

        foreach ($this->deliveries($ep) as $d) {
            $ticket = json_decode($d['payload'], true)['data']['ticket'];
            $this->assertSame('INC-2098', $ticket['code']);
            $this->assertSame('Resolved', $ticket['status']);
            $this->assertNotNull($ticket['resolved_at']);
        }
    }

    public function testApprovingARequestSendsTicketApproved(): void
    {
        $ep = $this->endpoint(['ticket.approved']);
        $sr = $this->db->table('tickets')->where('code', 'SR-4382')->get()->getRowArray();
        $this->db->table('tickets')->where('id', $sr['id'])->update(['status' => 'Pending']);
        $this->db->table('ticket_approvals')->insert([
            'ticket_id' => (int) $sr['id'], 'required_of' => 'Manager', 'status' => 'Pending', 'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->postForm('app/tickets/SR-4382/approve', [], $this->sessionFor(1))->assertRedirectTo('/app/tickets/SR-4382');
        $this->assertSame('Approved', $this->db->table('ticket_approvals')->where('ticket_id', $sr['id'])->get()->getRow()->status);

        $this->assertSame(['ticket.approved'], array_column($this->deliveries($ep), 'event'));
    }

    public function testTimeBasedAutomationSendsTicketTimeReached(): void
    {
        $ep = $this->endpoint(['ticket.time_reached']);
        $this->db->table('automations')->insert([
            'name'       => 'Tag old pending', 'when_event' => 'Time is reached',
            'conditions' => json_encode([['field' => 'status', 'op' => 'equals', 'value' => 'Pending'], ['field' => 'hours_since_created', 'op' => 'gte', 'value' => '100']]),
            'actions'    => json_encode([['type' => 'add_tag', 'value' => 'old']]), 'runs' => 0, 'active' => 1,
        ]);

        $this->assertSame(['INC-2092 — "Tag old pending": tagged "old"'], (new AutomationEngine())->run());

        $this->assertSame(['ticket.time_reached'], array_column($this->deliveries($ep), 'event'));
    }

    public function testRejectingARequestSendsTicketRejected(): void
    {
        $ep = $this->endpoint(['ticket.rejected']);
        $sr = $this->db->table('tickets')->where('code', 'SR-4382')->get()->getRowArray();
        $this->db->table('tickets')->where('id', $sr['id'])->update(['status' => 'Pending']);
        $this->db->table('ticket_approvals')->insert([
            'ticket_id' => (int) $sr['id'], 'required_of' => 'Manager', 'status' => 'Pending', 'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->postForm('app/tickets/SR-4382/reject', ['note' => 'Not in budget'], $this->sessionFor(1))->assertRedirectTo('/app/tickets/SR-4382');

        $this->assertSame(['ticket.rejected'], array_column($this->deliveries($ep), 'event'));
    }

    public function testSlaWarningRuleSendsTicketSlaWarning(): void
    {
        $ep = $this->endpoint(['ticket.sla_warning', 'ticket.time_reached']);
        $this->db->table('automations')->insert([
            'name'       => 'Warn at 80%', 'when_event' => 'Time is reached',
            'conditions' => json_encode([['field' => 'sla_pct', 'op' => 'gte', 'value' => '80']]),
            'actions'    => json_encode([['type' => 'add_tag', 'value' => 'sla-warning']]), 'runs' => 0, 'active' => 1,
        ]);

        $this->assertNotSame([], (new AutomationEngine())->run(), 'precondition: some seeded open ticket is past 80% of its SLA');

        $events = array_unique(array_column($this->deliveries($ep), 'event'));
        sort($events);
        $this->assertSame(['ticket.sla_warning', 'ticket.time_reached'], array_values($events));
    }

    // ------------------------------------------------ failure and retries

    public function testFailedAttemptIsRecordedAndRetriedAfterAMinute(): void
    {
        $ep = $this->endpoint();

        Webhooks::dispatch('ticket.created', ['ticket' => ['code' => 'INC-9999']]);

        $rows = $this->deliveries($ep);
        $this->assertCount(1, $rows);
        $d = $rows[0];
        $this->assertSame(1, (int) $d['attempts']);
        $this->assertNull($d['status']);
        $this->assertNull($d['delivered_at']);
        $this->assertStringStartsWith('Error: That address is on a private or reserved network.', $d['response_excerpt']);
        $this->assertScheduledIn(Webhooks::BACKOFF[0], $d['next_attempt_at']);

        $row = $this->endpointRow($ep);
        $this->assertSame(1, (int) $row['failures']);
        $this->assertNull($row['last_status']);
        $this->assertNull($row['last_delivered_at']);
    }

    public function testRetriesFollowTheBackoffScheduleThenStop(): void
    {
        $ep = $this->endpoint();
        Webhooks::dispatch('ticket.created', ['ticket' => ['code' => 'INC-9999']]);
        $id = (int) $this->deliveries($ep)[0]['id'];

        foreach (array_slice(Webhooks::BACKOFF, 1) as $i => $delay) {
            $this->assertSame(0, Webhooks::retryDue(), 'nothing is due before its time');
            $this->makeDue($id);
            $this->assertSame(1, Webhooks::retryDue());
            $d = $this->delivery($id);
            $this->assertSame($i + 2, (int) $d['attempts']);
            $this->assertScheduledIn($delay, $d['next_attempt_at'], 'attempt ' . ($i + 2) . ' waits ' . $delay . 's');
        }

        // Sixth failure: the schedule is exhausted and the delivery is left for the log.
        $this->makeDue($id);
        $this->assertSame(1, Webhooks::retryDue());
        $d = $this->delivery($id);
        $this->assertSame(count(Webhooks::BACKOFF) + 1, (int) $d['attempts']);
        $this->assertNull($d['next_attempt_at']);
        $this->assertNull($d['delivered_at']);
        $this->assertSame(0, Webhooks::retryDue());
        $this->assertSame(count(Webhooks::BACKOFF) + 1, (int) $this->endpointRow($ep)['failures']);
    }

    public function testEndpointIsSwitchedOffAfterTwentyConsecutiveFailures(): void
    {
        $ep = $this->endpoint(['*'], ['failures' => Webhooks::DISABLE_AFTER - 1]);

        Webhooks::dispatch('ticket.created', ['ticket' => ['code' => 'INC-9999']]);

        $row = $this->endpointRow($ep);
        $this->assertSame(0, (int) $row['active']);
        $this->assertSame(Webhooks::DISABLE_AFTER, (int) $row['failures']);
        $this->assertSame(1, $this->db->table('audit_log')->where('action', 'webhook.auto_disabled')->countAllResults());

        // A dead endpoint stops generating work.
        Webhooks::dispatch('ticket.created', ['ticket' => ['code' => 'INC-9998']]);
        $this->assertCount(1, $this->deliveries($ep));
    }

    public function testDueDeliveryForADisabledEndpointIsDroppedNotSent(): void
    {
        $ep = $this->endpoint();
        Webhooks::dispatch('ticket.created', ['ticket' => ['code' => 'INC-9999']]);
        $id = (int) $this->deliveries($ep)[0]['id'];
        $this->db->table('webhook_endpoints')->where('id', $ep)->update(['active' => 0]);
        $this->makeDue($id);

        $this->assertSame(0, Webhooks::retryDue());

        $d = $this->delivery($id);
        $this->assertSame(1, (int) $d['attempts'], 'no attempt was made');
        $this->assertNull($d['next_attempt_at'], 'and it is no longer queued');
    }

    public function testRetryRunSkipsDeliveriesLeasedOrAlreadyDelivered(): void
    {
        $ep = $this->endpoint();
        Webhooks::dispatch('ticket.created', ['ticket' => ['code' => 'INC-9999']]);
        Webhooks::dispatch('ticket.updated', ['ticket' => ['code' => 'INC-9999']]);
        [$leased, $delivered] = array_map('intval', array_column($this->deliveries($ep), 'id'));

        // Another run claimed this one a moment ago and is sending it now.
        $this->db->table('webhook_deliveries')->where('id', $leased)
            ->update(['next_attempt_at' => date('Y-m-d H:i:s', time() + Webhooks::LEASE)]);
        // This one went through on an earlier attempt.
        $this->db->table('webhook_deliveries')->where('id', $delivered)
            ->update(['delivered_at' => date('Y-m-d H:i:s'), 'next_attempt_at' => date('Y-m-d H:i:s', time() - 60)]);

        $this->assertSame(0, Webhooks::retryDue());
        $this->assertSame(1, (int) $this->delivery($leased)['attempts']);
        $this->assertSame(1, (int) $this->delivery($delivered)['attempts']);
    }

    public function testRetryNowRefusesADeliveryAnotherRunHasJustClaimed(): void
    {
        $ep = $this->endpoint();
        Webhooks::dispatch('ticket.created', ['ticket' => ['code' => 'INC-9999']]);
        $id = (int) $this->deliveries($ep)[0]['id'];
        $this->makeDue($id);
        $stale = $this->delivery($id);

        // A retry run claims it between our read and our claim.
        $claim = new ReflectionMethod(Webhooks::class, 'claim');
        $this->assertTrue($claim->invoke(null, $stale));
        $this->assertFalse($claim->invoke(null, $stale), 'the copy we read is now stale');

        // Admin → Retry reads the row afresh, so it can still claim it once.
        $this->assertFalse(Webhooks::retryNow($id), 'a refused address is still a failure');
        $this->assertSame(2, (int) $this->delivery($id)['attempts']);
    }

    // --------------------------------------------- signing secret storage

    public function testSecretShownOnceAtCreationIsTheOneUsedForSigning(): void
    {
        $result = $this->postForm('app/admin/webhooks', [
            'name' => 'Ops bridge', 'url' => 'https://93.184.216.34/tickethub', 'events' => ['ticket.created', 'ticket.resolved', 'nonsense'],
        ], $this->sessionFor(1));

        $result->assertRedirectTo('/app/admin/webhooks');
        $row = $this->db->table('webhook_endpoints')->where('name', 'Ops bridge')->get()->getRowArray();
        $this->assertNotNull($row);
        $this->assertSame(['ticket.created', 'ticket.resolved'], json_decode($row['events'], true), 'unknown events are dropped');

        $secret = (string) ($_SESSION['new_webhook_secret'] ?? '');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $secret);
        $this->assertSame($secret, Webhooks::secret($row));
        if (Settings::encryptionAvailable()) {
            $this->assertStringNotContainsString($secret, $row['secret'], 'stored encrypted at rest');
        }
    }

    public function testRotatingTheSecretReplacesItAndClearsTheFailureStreak(): void
    {
        $ep  = $this->endpoint(['*'], ['failures' => 7, 'url' => 'https://93.184.216.34/old']);
        $old = Webhooks::secret($this->endpointRow($ep));

        $this->postForm('app/admin/webhooks/' . $ep, [
            'name' => 'Renamed', 'url' => 'https://93.184.216.34/new', 'events' => ['ticket.closed'], 'rotate_secret' => '1',
        ], $this->sessionFor(1))->assertRedirectTo('/app/admin/webhooks');

        $row    = $this->endpointRow($ep);
        $secret = (string) ($_SESSION['new_webhook_secret'] ?? '');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $secret);
        $this->assertNotSame($old, $secret);
        $this->assertSame($secret, Webhooks::secret($row));
        $this->assertSame(0, (int) $row['failures']);
        $this->assertSame(['ticket.closed'], json_decode($row['events'], true));
    }

    // ------------------------------------------------------ outbound guard

    private function createEndpoint(string $url): TestResponse
    {
        return $this->postForm('app/admin/webhooks', ['name' => 'Guarded', 'url' => $url, 'events' => ['*']], $this->sessionFor(1));
    }

    public function testAdminCannotPointAWebhookAtInternalAddresses(): void
    {
        $cases = [
            'http://169.254.169.254/latest/meta-data/' => 'That address (loopback, link-local or cloud metadata) is not allowed.',
            'http://127.0.0.1:8081/api/tickets'        => 'That address (loopback, link-local or cloud metadata) is not allowed.',
            'http://localhost/hook'                    => 'That host is not allowed.',
            'http://10.1.2.3/hook'                     => 'That address is on a private or reserved network. Internal targets are blocked unless an administrator allows them.',
            'gopher://93.184.216.34/'                  => 'Only http and https URLs are allowed.',
        ];

        foreach ($cases as $url => $why) {
            $this->createEndpoint($url)->assertSessionHas('toast', ['msg' => 'URL rejected — ' . $why, 'kind' => 'warn']);
        }

        $this->assertSame(0, $this->db->table('webhook_endpoints')->countAllResults());
    }

    public function testAllowingPrivateNetworksStillBlocksLoopbackAndMetadata(): void
    {
        $this->postForm('app/admin/webhooks/outbound-policy', ['outbound_allow_private' => '1'], $this->sessionFor(1));
        $this->assertSame('1', Settings::get('outbound_allow_private'));

        $this->createEndpoint('http://10.1.2.3/hook');
        $this->createEndpoint('http://169.254.169.254/latest/meta-data/');

        $this->assertSame(['http://10.1.2.3/hook'], array_column($this->db->table('webhook_endpoints')->get()->getResultArray(), 'url'));
    }

    public function testTestSendToAnEndpointThatNowPointsInsideIsRefusedAtSendTime(): void
    {
        // Stored before the guard existed, or a host that later re-resolves inside.
        $ep = $this->endpoint(['ticket.created'], ['url' => 'http://169.254.169.254/latest/meta-data/']);

        $result = $this->postForm('app/admin/webhooks/' . $ep . '/test', [], $this->sessionFor(1));

        $result->assertSessionHas('toast', ['msg' => 'Test failed — see the delivery log', 'kind' => 'bad']);
        $rows = $this->deliveries($ep);
        $this->assertCount(1, $rows);
        $this->assertSame('webhook.test', $rows[0]['event']);
        $this->assertSame('Error: That address (loopback, link-local or cloud metadata) is not allowed.', $rows[0]['response_excerpt']);
    }

    public function testOnlyAdministratorsCanManageWebhooks(): void
    {
        $devin = (int) $this->userByEmail('devin.park@tickethub.co')['id'];

        $this->postForm('app/admin/webhooks', ['name' => 'Sneaky', 'url' => 'https://93.184.216.34/x', 'events' => ['*']], $this->sessionFor($devin));

        $this->assertSame(0, $this->db->table('webhook_endpoints')->countAllResults());
    }
}
