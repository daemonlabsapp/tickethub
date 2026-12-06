<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\AutomationEngine;
use App\Libraries\TicketTransitions;
use Tests\Support\ApiRequests;
use Tests\Support\FeatureTestCase;

/**
 * App\Libraries\TicketTransitions, the one place a ticket's status changes,
 * and the differences between the old paths it settled:
 *   - moving a ticket to the status it already has changes nothing (the
 *     Resolve button, the status menu and rules used to stamp a new
 *     resolved_at and, for Resolved, send the resolution email again);
 *   - an agent's API reply records the first response, as the ticket page
 *     and email replies do;
 *   - a requester's API reply to a Pending ticket resumes it, as a portal or
 *     email reply does;
 *   - approval decision notes are linked to their approval row, and only the
 *     link (not the note's wording) makes them a decision.
 *
 * Fixtures (TicketHubSeeder): Maya id 1 Administrator; Devin id 2 Agent in
 * group 1; Jordan id 7 Requester. INC-2088 is Open in group 1 (Devin);
 * INC-2097 is Pending, Jordan's; SR-4382 is a service request in group 3.
 *
 * @internal
 */
final class TicketTransitionsTest extends FeatureTestCase
{
    use ApiRequests;

    protected function setUp(): void
    {
        parent::setUp();
        // Seeded rules would add their own edits to the tickets under test.
        $this->db->table('automations')->update(['active' => 0]);
    }

    private function ticket(string $code): array
    {
        $t = $this->db->table('tickets')->where('code', $code)->get()->getRowArray();
        $this->assertNotNull($t, 'Seeded ticket ' . $code . ' missing');

        return $t;
    }

    private function notes(string $code): array
    {
        return array_column($this->db->table('ticket_messages')->where('ticket_id', (int) $this->ticket($code)['id'])
            ->where('kind', 'system')->orderBy('id')->get()->getResultArray(), 'body');
    }

    // ------------------------------------------------------------ the rules

    public function testResolvedAtFollowsTheStatus(): void
    {
        $now = '2026-12-01 10:00:00';
        $this->assertSame(['resolved_at' => $now], TicketTransitions::resolvedAt(['resolved_at' => null], 'Resolved', $now));
        $this->assertSame(['resolved_at' => null], TicketTransitions::resolvedAt(['resolved_at' => '2026-11-01 00:00:00'], 'Open', $now));
        $this->assertSame([], TicketTransitions::resolvedAt(['resolved_at' => '2026-11-01 00:00:00'], 'Closed', $now), 'closing keeps the resolution');
        $this->assertSame(['resolved_at' => $now], TicketTransitions::resolvedAt(['resolved_at' => null], 'Closed', $now), 'closed straight from open');
        $this->assertSame([], TicketTransitions::columns(['status' => 'Open'], 'Open', $now), 'no move, no columns');
    }

    public function testColumnsCountAReopenAndOpenAPause(): void
    {
        $t = $this->ticket('INC-2088');

        $paused = TicketTransitions::columns($t, 'Pending');
        $this->assertNotNull($paused['paused_at'] ?? null);
        $this->assertSame(['resolved_at' => null], array_intersect_key($paused, ['resolved_at' => 1]));

        $reopen = TicketTransitions::columns(['status' => 'Resolved', 'reopen_count' => 2, 'resolved_at' => '2026-11-01 00:00:00'] + $t, 'Open');
        $this->assertSame(3, $reopen['reopen_count']);
    }

    public function testRefusalNamesTheGuard(): void
    {
        $t = $this->ticket('SR-4382');
        $this->assertSame(TicketTransitions::INVALID, TicketTransitions::refusal($t, 'Done'));
        $this->assertNull(TicketTransitions::refusal($t, 'Resolved'));

        $this->db->table('ticket_approvals')->insert(['ticket_id' => (int) $t['id'], 'required_of' => 'Manager', 'status' => 'Pending', 'created_at' => date('Y-m-d H:i:s')]);
        $this->assertSame(TicketTransitions::AWAITING_APPROVAL, TicketTransitions::refusal($t, 'Resolved'));
        $this->assertNull(TicketTransitions::refusal($t, 'Pending'));

        $this->db->table('ticket_approvals')->where('ticket_id', (int) $t['id'])->update(['status' => 'Rejected']);
        $closed = ['status' => 'Closed'] + $t;
        $this->assertSame(TicketTransitions::REJECTED_REQUEST, TicketTransitions::refusal($closed, 'Open'));
        $this->assertNull(TicketTransitions::refusal($closed, 'Resolved'));
    }

    // ------------------------------------------------------------ same status: nothing

    public function testResolvingAResolvedTicketAgainChangesNothing(): void
    {
        $this->postForm('app/tickets/INC-2088/resolve', [], $this->sessionFor(1))->assertRedirect();
        $first = $this->ticket('INC-2088');
        $this->assertSame('Resolved', $first['status']);
        $this->assertSame(['Status changed to Resolved'], array_values(array_filter($this->notes('INC-2088'), static fn ($n) => str_starts_with($n, 'Status'))));

        // The resolution email mints the rating link; clear it to see whether
        // a second one goes out.
        $this->db->table('tickets')->where('id', $first['id'])->update(['csat_token' => null, 'resolved_at' => '2026-01-01 00:00:00']);
        $this->postForm('app/tickets/INC-2088/resolve', [], $this->sessionFor(1))->assertRedirect();
        $this->postForm('app/tickets/INC-2088/update', ['field' => 'status', 'value' => 'Resolved'], $this->sessionFor(1))->assertRedirect();

        $again = $this->ticket('INC-2088');
        $this->assertSame('2026-01-01 00:00:00', $again['resolved_at'], 'resolved_at did not move');
        $this->assertNull($again['csat_token'], 'no second resolution email');
        $this->assertCount(1, array_filter($this->notes('INC-2088'), static fn ($n) => $n === 'Status changed to Resolved'));
    }

    public function testRuleSettingTheCurrentStatusKeepsResolvedAt(): void
    {
        $t = $this->ticket('INC-2088');
        $this->db->table('tickets')->where('id', $t['id'])->update(['status' => 'Resolved', 'resolved_at' => '2026-01-01 00:00:00']);
        $this->db->table('automations')->insert([
            'name'       => 'Resolve on update', 'when_event' => 'Ticket is updated',
            'conditions' => json_encode([['field' => 'subject', 'op' => 'contains', 'value' => 'Teams']]),
            'actions'    => json_encode([['type' => 'set_status', 'value' => 'Resolved']]), 'runs' => 0, 'active' => 1,
        ]);

        $out = (new AutomationEngine())->event('Ticket is updated', (int) $t['id']);

        $this->assertSame(['INC-2088 — "Resolve on update": status → Resolved'], $out, 'the rule still reports what it did');
        $this->assertSame('2026-01-01 00:00:00', $this->ticket('INC-2088')['resolved_at']);
    }

    public function testRuleStillResolvesAndClosesWithTheUsualTimestamps(): void
    {
        $t = $this->ticket('INC-2088');
        $this->db->table('automations')->insert([
            'name'    => 'Close it', 'when_event' => 'Ticket is updated', 'conditions' => '[]',
            'actions' => json_encode([['type' => 'set_status', 'value' => 'Closed'], ['type' => 'set_priority', 'value' => 'High']]), 'runs' => 0, 'active' => 1,
        ]);

        (new AutomationEngine())->event('Ticket is updated', (int) $t['id']);

        $after = $this->ticket('INC-2088');
        $this->assertSame(['Closed', 'High'], [$after['status'], $after['priority']]);
        $this->assertNotNull($after['resolved_at'], 'closed straight from open: that is the resolution');
    }

    // ------------------------------------------------------------ replies

    public function testAgentApiReplyRecordsTheFirstResponse(): void
    {
        $this->db->table('tickets')->where('code', 'INC-2088')->update(['responded_at' => null, 'status' => 'New']);

        $this->apiJson($this->token(1))->post('api/tickets/INC-2088/reply', ['body' => 'On it.'])->assertStatus(201);

        $t = $this->ticket('INC-2088');
        $this->assertNotNull($t['responded_at']);
        $this->assertSame('Open', $t['status']);
    }

    public function testRequesterApiReplyResumesAPendingTicket(): void
    {
        $this->db->table('tickets')->where('code', 'INC-2097')->update(['paused_at' => date('Y-m-d H:i:s', time() - 3600)]);
        $before = $this->ticket('INC-2097');
        $this->assertSame('Pending', $before['status']);

        $this->apiJson($this->token(7))->post('api/tickets/INC-2097/reply', ['body' => 'Tried again, still failing.'])->assertStatus(201);

        $t = $this->ticket('INC-2097');
        $this->assertSame('Open', $t['status']);
        $this->assertNull($t['paused_at'], 'the clock runs again');
        $this->assertSame($before['responded_at'], $t['responded_at'], 'a requester reply is not a response');
    }

    public function testPortalReplyResumesAPendingTicketWithoutANote(): void
    {
        $notes = $this->notes('INC-2097');
        $this->postForm('portal/tickets/INC-2097/reply', ['body' => 'Here is the screenshot.'], $this->sessionFor(7))->assertRedirect();

        $this->assertSame('Open', $this->ticket('INC-2097')['status']);
        $this->assertSame($notes, $this->notes('INC-2097'));
    }

    public function testResolveOnSendResolvesWithOneNote(): void
    {
        $this->postForm('app/tickets/INC-2088/message', ['body' => 'Fixed, closing out.', 'resolve_on_send' => '1'], $this->sessionFor(1))->assertRedirect();

        $t = $this->ticket('INC-2088');
        $this->assertSame('Resolved', $t['status']);
        $this->assertNotNull($t['resolved_at']);
        $this->assertSame(['Status changed to Resolved'], array_values(array_filter($this->notes('INC-2088'), static fn ($n) => str_starts_with($n, 'Status'))));
    }

    // ------------------------------------------------------------ approvals

    public function testDecisionNoteIsLinkedToItsApproval(): void
    {
        $sr = $this->ticket('SR-4382');
        $this->db->table('tickets')->where('id', $sr['id'])->update(['status' => 'Pending']);
        $this->db->table('ticket_approvals')->insert(['ticket_id' => (int) $sr['id'], 'required_of' => 'Manager', 'status' => 'Pending', 'created_at' => date('Y-m-d H:i:s')]);
        $apId = (int) $this->db->insertID();

        $this->postForm('app/tickets/SR-4382/approve', ['note' => 'Fine'], $this->sessionFor(1))->assertRedirectTo('/app/tickets/SR-4382');

        $note = $this->db->table('ticket_messages')->where('ticket_id', (int) $sr['id'])->where('kind', 'system')->orderBy('id', 'DESC')->get()->getRowArray();
        $this->assertSame('Approved by Maya Ortiz — Fine; SLA clock started', $note['body']);
        $this->assertSame($apId, (int) $note['approval_id']);
        $t = $this->ticket('SR-4382');
        $this->assertSame(['Open', null, '0'], [$t['status'], $t['paused_at'], (string) $t['paused_seconds']]);
    }

    public function testAnUnlinkedNoteThatReadsLikeADecisionIsNotOne(): void
    {
        $this->db->table('webhook_endpoints')->insert([
            // A blocked address: the delivery is recorded but never leaves.
            'name'   => 'Receiver', 'url' => 'http://169.254.169.254/hook', 'secret' => 'whsec-test-secret',
            'events' => json_encode(['ticket.approved', 'ticket.rejected']), 'active' => 1, 'failures' => 0, 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $t = $this->ticket('INC-2088');
        $this->db->table('ticket_messages')->insert([
            'ticket_id' => (int) $t['id'], 'kind' => 'system', 'user_id' => 1,
            'body'      => 'Approved by the change board', 'attachments' => '[]', 'created_at' => date('Y-m-d H:i:s'),
        ]);

        (new AutomationEngine())->event('Ticket is updated', (int) $t['id']);

        $this->assertSame(0, $this->db->table('webhook_deliveries')->countAllResults());
    }
}
