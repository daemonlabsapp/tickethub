<?php

namespace App\Database\Migrations;

use App\Libraries\SlaPolicy;
use CodeIgniter\Database\Migration;

/**
 * SLA policies get an explicit priority, so a policy named "Gold" can apply.
 * Backfill: a policy whose name mentions exactly one priority word gets that
 * priority; the rest stay NULL and keep matching by name (SlaPolicy::pick).
 */
class SlaPriority extends Migration
{
    public function up()
    {
        $this->db->query('ALTER TABLE slas ADD COLUMN priority VARCHAR(20) NULL AFTER name');

        foreach ($this->db->table('slas')->select('id, name')->get()->getResultArray() as $s) {
            $p = SlaPolicy::priorityFromName((string) $s['name']);
            if ($p !== null) {
                $this->db->table('slas')->where('id', $s['id'])->update(['priority' => $p]);
            }
        }
    }

    public function down()
    {
        $this->db->query('ALTER TABLE slas DROP COLUMN priority');
    }
}
