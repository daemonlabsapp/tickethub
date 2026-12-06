<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Cc on tickets: email addresses copied on the requester's emails, as other
 * help desks do. Unlike watchers these need no account; user_id is filled in
 * when the address belongs to one. See App\Libraries\TicketCc.
 *
 * The address column is binary-collated on purpose: users.email is accent-
 * and case-insensitive, and a Cc'd "devin@tickethüb.co" must never be taken
 * for devin@tickethub.co when deciding who may reply by email. Addresses are
 * stored lower-cased.
 */
class TicketCc extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('ticket_cc')) {
            return;
        }
        $this->db->query('CREATE TABLE ticket_cc (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            ticket_id INT UNSIGNED NOT NULL,
            email VARCHAR(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            user_id INT UNSIGNED NULL,
            added_by INT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uniq_ticket_cc (ticket_id, email),
            INDEX idx_cc_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    public function down()
    {
        $this->db->query('DROP TABLE IF EXISTS ticket_cc');
    }
}
