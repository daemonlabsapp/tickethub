<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Admin-managed ticket categories (Admin → Ticket setup → Categories).
 *
 * Seeded with the categories that used to be hard-coded (TH_CATEGORIES, in
 * that order) plus any other non-empty value already on a ticket, so every
 * existing ticket's category is on the list. The list here is a frozen copy
 * on purpose: a migration must not change when the helper does.
 */
class TicketCategories extends Migration
{
    private const SEED = ['Network', 'Hardware', 'Software', 'Access', 'Email', 'Printing', 'Security', 'Facilities'];

    public function up()
    {
        $this->db->query('CREATE TABLE IF NOT EXISTS ticket_categories (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(40) NOT NULL,
            position INT NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            UNIQUE KEY uq_ticket_categories_name (name),
            INDEX idx_ticket_categories_position (position)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        if ($this->db->table('ticket_categories')->countAllResults() > 0) {
            return;
        }

        $names = self::SEED;
        $seen  = array_map('mb_strtolower', $names);
        if ($this->db->tableExists('tickets')) {
            $rows = $this->db->query("SELECT DISTINCT category FROM tickets WHERE category IS NOT NULL AND TRIM(category) <> '' ORDER BY category")->getResultArray();

            foreach ($rows as $r) {
                $name = mb_substr(trim((string) $r['category']), 0, 40);
                if ($name !== '' && ! in_array(mb_strtolower($name), $seen, true)) {
                    $names[] = $name;
                    $seen[]  = mb_strtolower($name);
                }
            }
        }

        // INSERT IGNORE: the column collation may treat two spellings found on
        // old tickets (case or accents) as the same name; the first one wins.
        $now = date('Y-m-d H:i:s');

        foreach ($names as $i => $name) {
            $this->db->table('ticket_categories')->ignore(true)->insert([
                'name' => $name, 'position' => ($i + 1) * 10, 'active' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down()
    {
        $this->db->query('DROP TABLE IF EXISTS ticket_categories');
    }
}
