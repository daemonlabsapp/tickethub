<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\FeatureTestCase;

/**
 * Server-side workflow guards from the December 2026 audit:
 *   - a rejected service request stays closed (agents, portal, automations);
 *   - requesters reopen only inside the admin's reopen window;
 *   - merging two requesters' tickets never shows one the other's messages.
 *
 * Fixtures (TicketHubSeeder): Maya id 1 Administrator, Devin id 2 Agent in
 * group 1, Jordan id 7 Requester. SR-4379 is group 1, requested by Jordan.
 *
 * @internal
 */
final class WorkflowGuardsTest extends FeatureTestCase
{
    private const CODE = 'SR-4379';

    private function ticket(string $code = self::CODE): array
    {
        $t = $this->db->table('tickets')->where('code', $code)->get()->getRowArray();
        $this->assertNotNull($t, 'Seeded ticket ' . $code . ' missing');

        return $t;
    }

    private function finish(string $status, string $resolvedAt): void
    {
        $this->db->table('tickets')->where('code', self::CODE)
            ->update(['status' => $status, 'resolved_at' => $resolvedAt]);
    }

    private function reject(): void
    {
        $this->db->table('ticket_approvals')->insert([
            'ticket_id'  => (int) $this->ticket()['id'], 'required_of' => 'Manager',
            'status'     => 'Rejected', 'decided_by' => 1, 'created_at' => date('Y-m-d H:i:s'),
            'decided_at' => date('Y-m-d H:i:s'),
        ]);
        $this->finish('Closed', date('Y-m-d H:i:s'));
    }

    private function devin(): array
    {
        return $this->sessionFor((int) $this->userByEmail('devin.park@tickethub.co')['id']);
    }

    private function jordan(): array
    {
        return $this->sessionFor(7);
    }

    public function testAgentCannotReopenARejectedRequest(): void
    {
        $this->reject();

        $this->postForm('app/tickets/' . self::CODE . '/reopen', [], $this->devin());

        $this->assertSame('Closed', $this->ticket()['status']);
    }

    public function testAgentCannotSetARejectedRequestBackToOpen(): void
    {
        $this->reject();

        $this->postForm('app/tickets/' . self::CODE . '/update', ['field' => 'status', 'value' => 'Open'], $this->devin());

        $this->assertSame('Closed', $this->ticket()['status']);
    }

    public function testRequesterReplyCannotReopenARejectedRequest(): void
    {
        $this->reject();

        $this->postForm('portal/tickets/' . self::CODE . '/reply', ['body' => 'Please do it anyway'], $this->jordan());

        $this->assertSame('Closed', $this->ticket()['status']);
        $this->assertSame(0, $this->db->table('ticket_messages')->where('body', 'Please do it anyway')->countAllResults());
    }

    public function testRequesterReplyCannotReopenOutsideTheWindow(): void
    {
        $this->finish('Resolved', date('Y-m-d H:i:s', time() - 30 * 86400));

        $this->postForm('portal/tickets/' . self::CODE . '/reply', ['body' => 'Old one'], $this->jordan());

        $this->assertSame('Resolved', $this->ticket()['status']);
    }

    public function testRequesterReplyReopensInsideTheWindow(): void
    {
        $this->finish('Resolved', date('Y-m-d H:i:s', time() - 3600));

        $this->postForm('portal/tickets/' . self::CODE . '/reply', ['body' => 'Still broken'], $this->jordan());

        $this->assertSame('Open', $this->ticket()['status']);
    }

    public function testRequesterCannotReopenAClosedTicketEvenRecently(): void
    {
        $this->finish('Closed', date('Y-m-d H:i:s', time() - 3600));

        $this->postForm('portal/tickets/' . self::CODE . '/reply', ['body' => 'Hello?'], $this->jordan());

        $this->assertSame('Closed', $this->ticket()['status']);
    }

    public function testMergingAnotherRequestersTicketKeepsItsMessagesInternal(): void
    {
        $target = $this->ticket();
        $other  = $this->db->table('tickets')
            ->where('requester_id !=', (int) $target['requester_id'])
            ->where('group_id', (int) $target['group_id'])
            ->get()->getRowArray();
        $this->assertNotNull($other, 'Need a second group-1 ticket with a different requester');
        $publicBefore = $this->db->table('ticket_messages')->where('ticket_id', $other['id'])
            ->whereIn('kind', ['description', 'reply'])->countAllResults();
        $this->assertGreaterThan(0, $publicBefore);

        $this->postForm('app/tickets/' . $other['code'] . '/merge', ['target' => $target['code']], $this->sessionFor(1));

        $this->assertNull($this->db->table('tickets')->where('id', $other['id'])->get()->getRowArray(), 'source is gone');
        // Everything that came across is internal: nothing the other requester
        // wrote is visible (description/reply) on the target.
        $this->assertSame(0, $this->db->table('ticket_messages')->where('ticket_id', $target['id'])
            ->where('user_id', (int) $other['requester_id'])->whereIn('kind', ['description', 'reply'])->countAllResults());
        $this->assertSame(1, $this->db->table('ticket_messages')->where('ticket_id', $target['id'])
            ->where('kind', 'description')->countAllResults(), 'only the target keeps a description');
    }
}
