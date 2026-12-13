<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\Attachments;
use App\Libraries\TicketAccess;
use App\Libraries\TicketIntake;
use Tests\Support\FeatureTestCase;

/**
 * Authorization and workflow, after the December 2026 security audit:
 *  - only the requester rates, once, and comments once within seven days (SEC-003);
 *  - deleting tickets is a manager's call (SEC-008);
 *  - organization sharing covers requesters' tickets only (SEC-009);
 *  - an approved change edited goes back for approval, and edits are audited (SEC-010);
 *  - a requester cannot unlock a pasted image by quoting its address (SEC-014);
 *  - out-of-scope tickets read as missing; task owners are staff (SEC-028).
 *
 * Fixtures (TicketHubSeeder): Maya id 1 Administrator; Devin id 2 Agent
 * (group 1); Aisha id 5 Agent (group 4); Jordan id 7 Requester (INC-2097,
 * assigned to Aisha, group 4).
 *
 * @internal
 */
final class AuditAuthzTest extends FeatureTestCase
{
    private const CODE = 'INC-2097';

    private function ticket(string $code = self::CODE): ?array
    {
        return $this->db->table('tickets')->where('code', $code)->get()->getRowArray();
    }

    private function resolve(array $set = []): void
    {
        $this->db->table('tickets')->where('code', self::CODE)
            ->update($set + ['status' => 'Resolved', 'resolved_at' => date('Y-m-d H:i:s', time() - 3600), 'csat_score' => null, 'csat_comment' => null, 'csat_rated_at' => null]);
    }

    // ------------------------------------------------------------ SEC-003

    public function testAnAgentCannotRateThroughThePortal(): void
    {
        $this->resolve(['csat_score' => 1, 'csat_comment' => 'Nobody helped', 'csat_rated_at' => date('Y-m-d H:i:s')]);

        $this->postForm('portal/tickets/' . self::CODE . '/rate', ['score' => 5], $this->sessionFor(5));

        $t = $this->ticket();
        $this->assertSame(1, (int) $t['csat_score']);
        $this->assertSame('Nobody helped', $t['csat_comment']);
    }

    public function testTheRequesterRatesOnceAndCommentsOnceWithinAWeek(): void
    {
        $this->resolve();
        $jordan = $this->sessionFor(7);

        $this->postForm('portal/tickets/' . self::CODE . '/rate', ['score' => 2], $jordan);
        $this->assertSame(2, (int) $this->ticket()['csat_score']);
        $this->assertNotNull($this->ticket()['csat_rated_at']);

        $this->postForm('portal/tickets/' . self::CODE . '/rate', ['score' => 5], $jordan);
        $this->assertSame(2, (int) $this->ticket()['csat_score'], 'the first score stands');

        $this->postForm('portal/tickets/' . self::CODE . '/rate', ['comment' => 'Slow'], $jordan);
        $this->postForm('portal/tickets/' . self::CODE . '/rate', ['comment' => 'Rewritten'], $jordan);
        $this->assertSame('Slow', $this->ticket()['csat_comment'], 'one comment, never overwritten');

        $this->resolve(['csat_score' => 3, 'csat_rated_at' => date('Y-m-d H:i:s', time() - 30 * 86400)]);
        $this->postForm('portal/tickets/' . self::CODE . '/rate', ['comment' => 'Late'], $jordan);
        $this->assertNull($this->ticket()['csat_comment'], 'not a month later');
    }

    // ------------------------------------------------------------ SEC-008

    public function testOnlyManagersDeleteTickets(): void
    {
        $this->postForm('app/tickets/' . self::CODE . '/delete', [], $this->sessionFor(5))->assertRedirect();
        $this->assertNotNull($this->ticket(), 'an agent cannot delete');

        $id = (int) $this->ticket()['id'];
        $this->postForm('app/tickets/bulk', ['ids' => [$id], 'action' => 'delete'], $this->sessionFor(5))->assertRedirect();
        $this->assertNotNull($this->ticket(), 'nor in bulk');

        $this->postForm('app/tickets/' . self::CODE . '/delete', [], $this->sessionFor(1))->assertRedirect();
        $this->assertNull($this->ticket(), 'an administrator can');
    }

    public function testBulkDeleteIsCapped(): void
    {
        $intake = new TicketIntake();

        while ($this->db->table('tickets')->countAllResults() < 51) {
            $intake->create(['subject' => 'Filler', 'body' => 'x', 'requester_id' => 7, 'group_id' => 1]);
        }
        $ids    = array_map('intval', array_column($this->db->table('tickets')->select('id')->limit(51)->get()->getResultArray(), 'id'));
        $before = $this->db->table('tickets')->countAllResults();

        $this->postForm('app/tickets/bulk', ['ids' => $ids, 'action' => 'delete'], $this->sessionFor(1))->assertRedirect();

        $this->assertSame($before, $this->db->table('tickets')->countAllResults());
    }

    // ------------------------------------------------------------ SEC-009

    public function testSharingSkipsTicketsRaisedByStaffInTheOrganization(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('organizations')->insert(['name' => 'Acme', 'share_tickets' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $org = (int) $this->db->insertID();
        $this->db->table('users')->whereIn('id', [2, 7])->update(['org_id' => $org]);
        $staffTicket = $this->db->table('tickets')->where('requester_id !=', 7)->get()->getRowArray();
        $this->db->table('tickets')->where('id', $staffTicket['id'])->update(['requester_id' => 2]);
        $staffTicket['requester_id'] = 2;

        $jordan = $this->db->table('users')->where('id', 7)->get()->getRowArray();
        $this->assertFalse(TicketAccess::requesterCanSee($jordan, $staffTicket));
        $ids = array_map('intval', array_column(TicketAccess::scope($this->db->table('tickets'), $jordan)->get()->getResultArray(), 'id'));
        $this->assertNotContains((int) $staffTicket['id'], $ids);
    }

    // ------------------------------------------------------------ SEC-010

    public function testEditingAnApprovedChangeSendsItBackForApproval(): void
    {
        $this->db->table('changes')->insert([
            'code'      => 'CHG-9001', 'title' => 'Patch the firewall', 'risk' => 'Low', 'state' => 'Scheduled', 'type' => 'Normal',
            'owner_id'  => 1, 'window_at' => date('Y-m-d H:i:s', time() + 86400), 'plan' => 'Apply patch', 'backout' => 'Roll back',
            'approvals' => json_encode([['by' => 2, 'status' => 'Approved', 'decided_at' => date('Y-m-d H:i:s')]]),
        ]);
        $id = (int) $this->db->insertID();

        $this->postForm('app/changes/' . $id, ['title' => 'Patch the firewall', 'plan' => 'Disable the firewall'], $this->sessionFor(1))->assertRedirect();

        $c = $this->db->table('changes')->where('id', $id)->get()->getRowArray();
        $this->assertSame('Awaiting approval', $c['state']);
        $this->assertSame('Pending', json_decode($c['approvals'], true)[0]['status']);
        $this->assertSame(1, $this->db->table('audit_log')->where('action', 'change.updated')->like('detail', 'CHG-9001')->countAllResults());

        $this->db->table('changes')->where('id', $id)->update(['state' => 'Completed']);
        $this->postForm('app/changes/' . $id, ['title' => 'Rewritten history'], $this->sessionFor(1))->assertRedirect();
        $this->assertSame('Patch the firewall', $this->db->table('changes')->where('id', $id)->get()->getRow()->title);
    }

    // ------------------------------------------------------------ SEC-014

    public function testARequesterCannotUnlockAnImageByQuotingIt(): void
    {
        $t     = $this->ticket();
        $entry = ['n' => 'secret.png', 'f' => 'aaaabbbbccccddddeeeeffff00001111.png', 's' => 10, 'inline' => 1, 'by' => 5];
        $now   = date('Y-m-d H:i:s');

        $this->db->table('ticket_messages')->insert(['ticket_id' => $t['id'], 'kind' => 'reply', 'user_id' => 7, 'body' => '![x](/files/' . $entry['f'] . ')', 'attachments' => '[]', 'created_at' => $now]);
        $this->assertFalse(Attachments::inlineUnlocked($this->db, (int) $t['id'], $entry), "the requester's own reply unlocks nothing");

        $this->db->table('ticket_messages')->insert(['ticket_id' => $t['id'], 'kind' => 'reply', 'user_id' => 5, 'body' => 'See ![x](/files/' . $entry['f'] . ')', 'attachments' => '[]', 'created_at' => $now]);
        $this->assertTrue(Attachments::inlineUnlocked($this->db, (int) $t['id'], $entry), 'an agent showing it in a public reply does');

        $own = ['f' => '99998888777766665555444433332222.png', 'inline' => 1, 'by' => 7];
        $this->db->table('ticket_messages')->insert(['ticket_id' => $t['id'], 'kind' => 'reply', 'user_id' => 7, 'body' => '![me](/files/' . $own['f'] . ')', 'attachments' => '[]', 'created_at' => $now]);
        $this->assertTrue(Attachments::inlineUnlocked($this->db, (int) $t['id'], $own), 'their own paste in their own reply does');
    }

    // ------------------------------------------------------------ SEC-028

    public function testOutOfScopeReadsAsMissingAndTaskOwnersAreStaff(): void
    {
        $this->get('app/tickets/' . self::CODE, [], $this->sessionFor(2));
        $this->postForm('app/tickets/' . self::CODE . '/tasks', ['title' => 'x'], $this->sessionFor(2));
        $this->assertSame(lang('Tickets.toast.notFound'), session()->getFlashdata('toast')['msg'] ?? null);

        $this->postForm('app/tickets/' . self::CODE . '/tasks', ['title' => 'Call them', 'owner_id' => 7], $this->sessionFor(5))->assertRedirect();
        $this->assertSame(0, $this->db->table('ticket_tasks')->where('title', 'Call them')->countAllResults(), 'a requester cannot own a task');
        $this->postForm('app/tickets/' . self::CODE . '/tasks', ['title' => 'Call them', 'owner_id' => 5], $this->sessionFor(5))->assertRedirect();
        $this->assertSame(1, $this->db->table('ticket_tasks')->where('title', 'Call them')->countAllResults());
    }
}
