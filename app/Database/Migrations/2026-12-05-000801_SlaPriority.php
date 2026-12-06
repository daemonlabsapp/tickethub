<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * SLA policies get an explicit priority, so a policy named "Gold" can apply.
 * Backfill: a policy whose name mentions exactly one priority word gets that
 * priority; the rest stay NULL and keep matching by name (SlaPolicy::pick).
 *
 * The name matching is a frozen copy of SlaPolicy::priorityFromName() as it
 * was when this migration was written: a migration must not change when the
 * library does.
 */
class SlaPriority extends Migration
{
    private const PRIORITIES = ['Urgent', 'High', 'Medium', 'Low'];

    public function up()
    {
        $this->db->query('ALTER TABLE slas ADD COLUMN priority VARCHAR(20) NULL AFTER name');

        foreach ($this->db->table('slas')->select('id, name')->get()->getResultArray() as $s) {
            $p = self::priorityFromName((string) $s['name']);
            if ($p !== null) {
                $this->db->table('slas')->where('id', $s['id'])->update(['priority' => $p]);
            }
        }
    }

    public function down()
    {
        $this->db->query('ALTER TABLE slas DROP COLUMN priority');
    }

    /**
     * The priority a policy name implies: only when the name mentions exactly
     * one priority word, as a whole word, case-insensitively ("Low" matches
     * "Priority 4 — Low", not "Slow lane").
     */
    private static function priorityFromName(string $name): ?string
    {
        $found = array_values(array_filter(
            self::PRIORITIES,
            static fn ($p) => preg_match('/(?<![\p{L}\p{N}])' . preg_quote($p, '/') . '(?![\p{L}\p{N}])/iu', $name) === 1,
        ));

        return count($found) === 1 ? $found[0] : null;
    }
}
