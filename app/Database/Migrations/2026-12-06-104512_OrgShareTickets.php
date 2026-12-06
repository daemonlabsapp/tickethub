<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Organizations: opt-in "Members can see each other's tickets". Off by
 * default, so nothing changes for an existing organization until an admin
 * switches it on (see App\Libraries\TicketAccess).
 */
class OrgShareTickets extends Migration
{
    public function up()
    {
        if (! $this->db->fieldExists('share_tickets', 'organizations')) {
            $this->db->query('ALTER TABLE organizations ADD COLUMN share_tickets TINYINT(1) NOT NULL DEFAULT 0 AFTER notes');
        }
    }

    public function down()
    {
        if ($this->db->fieldExists('share_tickets', 'organizations')) {
            $this->db->query('ALTER TABLE organizations DROP COLUMN share_tickets');
        }
    }
}
