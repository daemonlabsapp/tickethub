<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Priority is ENUM('Urgent','High','Medium','Low') on tickets and problems but
 * free VARCHAR on ticket_templates, routing_rules and slas, so a stray value
 * ("high", "P1") could sit in a template or rule and only fail later, when it
 * was copied onto a ticket. Every writer already validates against the four
 * values; this makes the schema say so too.
 *
 * Existing values are normalised first: a known priority in any letter case
 * becomes its canonical spelling; anything else becomes NULL on the optional
 * columns (rules and SLA policies then simply do not set or match a priority)
 * and 'Medium' on templates, which always carry one.
 */
class PriorityEnum extends Migration
{
    private const ENUM = "ENUM('Urgent','High','Medium','Low')";

    /**
     * table => [definition after, definition before, value for anything unrecognised]
     */
    private const COLUMNS = [
        'ticket_templates' => [self::ENUM . " NOT NULL DEFAULT 'Medium'", "VARCHAR(20) NOT NULL DEFAULT 'Medium'", "'Medium'"],
        'routing_rules'    => [self::ENUM . ' NULL', 'VARCHAR(10) NULL', 'NULL'],
        'slas'             => [self::ENUM . ' NULL', 'VARCHAR(20) NULL', 'NULL'],
    ];

    public function up()
    {
        foreach (self::COLUMNS as $table => [$after, , $fallback]) {
            if (! $this->columnExists($table, 'priority')) {
                continue;
            }
            $this->db->query(
                "UPDATE `{$table}` SET priority = CASE LOWER(TRIM(priority))
                    WHEN 'urgent' THEN 'Urgent' WHEN 'high' THEN 'High'
                    WHEN 'medium' THEN 'Medium' WHEN 'low' THEN 'Low'
                    ELSE {$fallback} END
                 WHERE priority IS NOT NULL",
            );
            $this->db->query("ALTER TABLE `{$table}` MODIFY priority {$after}");
        }
    }

    public function down()
    {
        foreach (self::COLUMNS as $table => [, $before]) {
            if ($this->columnExists($table, 'priority')) {
                $this->db->query("ALTER TABLE `{$table}` MODIFY priority {$before}");
            }
        }
    }

    /**
     * Read fresh from information_schema: the connection caches column lists,
     * and an earlier step of the same run may have filled that cache.
     */
    private function columnExists(string $table, string $column): bool
    {
        return (bool) $this->db->query(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            [$table, $column],
        )->getRowArray();
    }
}
