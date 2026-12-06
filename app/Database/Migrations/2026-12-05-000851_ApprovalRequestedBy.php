<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Who raised a request that needs approval. Agents and supervisors can raise
 * a catalog request on someone else's behalf (Catalog → Request for…), and
 * the ticket only records the person it is for, so a supervisor could raise
 * a request and then sign it off themselves. Existing rows stay NULL (not
 * recorded); only the requester check applies to them.
 */
class ApprovalRequestedBy extends Migration
{
    public function up()
    {
        if (! $this->db->fieldExists('requested_by', 'ticket_approvals')) {
            $this->db->query('ALTER TABLE ticket_approvals ADD COLUMN requested_by INT UNSIGNED NULL AFTER required_of');
        }
    }

    public function down()
    {
        if ($this->db->fieldExists('requested_by', 'ticket_approvals')) {
            $this->db->query('ALTER TABLE ticket_approvals DROP COLUMN requested_by');
        }
    }
}
