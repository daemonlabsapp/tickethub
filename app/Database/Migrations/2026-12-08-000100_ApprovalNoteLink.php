<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Approval decisions were recognised by the English wording of their system
 * note ("Approved by …", "Rejected by …"), matched every time the outbound
 * webhooks looked at a ticket's recent messages. The note now carries a link
 * to the ticket_approvals row it records (ticket_messages.approval_id), and
 * the decision is read from that row.
 *
 * Existing notes are linked once, here, with the old match: a system note
 * starting "Approved by " or "Rejected by " (letter case as written) is
 * linked to the same ticket's approval with that decision, the one decided
 * closest to when the note was written. A note with no such approval row is
 * left unlinked.
 *
 * No foreign key: approval rows only go away together with their ticket,
 * and its messages with it.
 */
class ApprovalNoteLink extends Migration
{
    public function up()
    {
        if (! $this->db->fieldExists('approval_id', 'ticket_messages')) {
            $this->db->query('ALTER TABLE ticket_messages ADD COLUMN approval_id INT UNSIGNED NULL AFTER kind, ADD INDEX idx_approval (approval_id)');
            $this->db->resetDataCache();
        }
        if (! $this->db->tableExists('ticket_approvals')) {
            return;
        }

        $notes = $this->db->query(
            "SELECT id, ticket_id, body, created_at FROM ticket_messages
              WHERE kind = 'system' AND approval_id IS NULL AND (body LIKE 'Approved by %' OR body LIKE 'Rejected by %')",
        )->getResultArray();

        foreach ($notes as $n) {
            // The old rule, exactly: case-sensitive, at the start of the note.
            if (! preg_match('/^(Approved|Rejected) by /', (string) $n['body'], $m)) {
                continue;
            }
            $ap = $this->db->query(
                'SELECT id FROM ticket_approvals WHERE ticket_id = ? AND status = ?
                  ORDER BY ABS(TIMESTAMPDIFF(SECOND, COALESCE(decided_at, created_at), ?)), id DESC LIMIT 1',
                [(int) $n['ticket_id'], $m[1], $n['created_at']],
            )->getRowArray();
            if ($ap) {
                $this->db->table('ticket_messages')->where('id', (int) $n['id'])->update(['approval_id' => (int) $ap['id']]);
            }
        }
    }

    public function down()
    {
        if ($this->db->fieldExists('approval_id', 'ticket_messages')) {
            $this->db->query('ALTER TABLE ticket_messages DROP INDEX idx_approval, DROP COLUMN approval_id');
            $this->db->resetDataCache();
        }
    }
}
