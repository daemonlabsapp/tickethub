<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Migrations\ApprovalNoteLink;
use Config\Database;
use Tests\Support\FeatureTestCase;

/**
 * 2026-12-08-000100_ApprovalNoteLink: ticket_messages.approval_id, and the
 * one-off backfill that links existing decision notes using the old wording
 * match ("Approved by " / "Rejected by " at the start, letter case as
 * written) to the same ticket's approval with that decision.
 *
 * @internal
 */
final class ApprovalNoteLinkMigrationTest extends FeatureTestCase
{
    protected bool $changesSchema = true;

    private function migration(): ApprovalNoteLink
    {
        return new ApprovalNoteLink(Database::forge($this->DBGroup));
    }

    private function note(int $ticketId, string $body, string $at): int
    {
        $this->db->table('ticket_messages')->insert([
            'ticket_id' => $ticketId, 'kind' => 'system', 'user_id' => 1, 'body' => $body, 'attachments' => '[]', 'created_at' => $at,
        ]);

        return (int) $this->db->insertID();
    }

    private function approval(int $ticketId, string $status, string $decidedAt): int
    {
        $this->db->table('ticket_approvals')->insert([
            'ticket_id'  => $ticketId, 'required_of' => 'Manager', 'status' => $status, 'decided_by' => 1,
            'created_at' => '2026-01-01 00:00:00', 'decided_at' => $decidedAt,
        ]);

        return (int) $this->db->insertID();
    }

    private function link(int $messageId): ?int
    {
        $v = $this->db->table('ticket_messages')->select('approval_id')->where('id', $messageId)->get()->getRow()->approval_id;

        return $v === null ? null : (int) $v;
    }

    public function testBackfillLinksDecisionNotesByTheOldWording(): void
    {
        $this->migration()->down();
        $this->db->resetDataCache();
        $this->assertFalse($this->db->fieldExists('approval_id', 'ticket_messages'));

        $sr = (int) $this->db->table('tickets')->where('code', 'SR-4382')->get()->getRow()->id;
        // Rejected, then raised again and approved: each note finds its own decision.
        $rejected = $this->approval($sr, 'Rejected', '2026-02-01 10:00:00');
        $approved = $this->approval($sr, 'Approved', '2026-03-01 10:00:00');
        $older    = $this->approval($sr, 'Approved', '2026-01-15 10:00:00');

        $noteRejected = $this->note($sr, 'Rejected by Maya Ortiz — not in budget', '2026-02-01 10:00:00');
        $noteApproved = $this->note($sr, 'Approved by Maya Ortiz; SLA clock started', '2026-03-01 10:00:01');
        $lowercase    = $this->note($sr, 'approved by nobody in particular', '2026-03-01 10:00:02');
        $elsewhere    = $this->note($sr, 'Status changed to Open. Approved by Maya', '2026-03-01 10:00:03');
        $noApproval   = $this->note((int) $this->db->table('tickets')->where('code', 'INC-2088')->get()->getRow()->id, 'Approved by Maya Ortiz', '2026-03-01 10:00:00');

        $this->migration()->up();
        $this->db->resetDataCache();

        $this->assertSame($rejected, $this->link($noteRejected));
        $this->assertSame($approved, $this->link($noteApproved), 'the approval decided closest to the note');
        $this->assertNotSame($older, $this->link($noteApproved));
        $this->assertNull($this->link($lowercase), 'the old match was case-sensitive');
        $this->assertNull($this->link($elsewhere), 'and anchored at the start');
        $this->assertNull($this->link($noApproval), 'no approval row on that ticket: left alone');

        // Running it again changes nothing.
        $this->migration()->up();
        $this->assertSame($approved, $this->link($noteApproved));
    }
}
