<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Indexes for the lookups the app does all day and was doing by full scan:
 * the queue filters and sorts on tickets (group, problem, SLA due date,
 * created/updated), the remember-me cookie lookup, team membership, an
 * asset's tickets, password-reset tokens and recent webhook deliveries.
 *
 * users.remember_selector becomes UNIQUE (the cookie lookup must find one
 * account); NULLs are allowed many times over, empty strings become NULL and
 * any selector shared by two accounts is cleared (those people sign in again).
 *
 * webhook_deliveries gains ticket_code so Webhooks::recentlySent() can find
 * "this event for this ticket, just now" by index instead of a LIKE over JSON
 * payloads. Old rows stay NULL: the check only looks back a few seconds.
 *
 * An index that already exists on the same columns (added by hand, say) is
 * left alone, and down() only drops what up() created.
 */
class MissingIndexes extends Migration
{
    /**
     * [table, index name, columns, unique]
     */
    private const INDEXES = [
        ['tickets', 'idx_tickets_group', ['group_id'], false],
        ['tickets', 'idx_tickets_problem', ['problem_id'], false],
        ['tickets', 'idx_tickets_res_due', ['res_due'], false],
        ['tickets', 'idx_tickets_updated', ['updated_at'], false],
        ['tickets', 'idx_tickets_created', ['created_at'], false],
        ['users', 'uq_users_remember_selector', ['remember_selector'], true],
        ['users', 'idx_users_group', ['group_id'], false],
        ['ticket_assets', 'idx_ticket_assets_asset', ['asset_id'], false],
        ['password_resets', 'idx_password_resets_token', ['token_hash'], false],
        ['webhook_deliveries', 'idx_webhook_deliveries_event', ['event', 'created_at'], false],
        ['webhook_deliveries', 'idx_webhook_deliveries_ticket', ['ticket_code', 'event', 'created_at'], false],
    ];

    public function up()
    {
        if (! $this->columnExists('webhook_deliveries', 'ticket_code')) {
            $this->db->query('ALTER TABLE webhook_deliveries ADD COLUMN ticket_code VARCHAR(12) NULL AFTER event');
        }

        // A UNIQUE selector: '' is not "no selector", and a duplicate (never
        // expected, the selector is random) must not block the index.
        $this->db->query("UPDATE users SET remember_selector = NULL, remember_validator = NULL, remember_expires = NULL WHERE remember_selector = ''");
        $this->db->query(
            'UPDATE users u JOIN (SELECT remember_selector AS s FROM users WHERE remember_selector IS NOT NULL
                                  GROUP BY remember_selector HAVING COUNT(*) > 1) d ON d.s = u.remember_selector
             SET u.remember_selector = NULL, u.remember_validator = NULL, u.remember_expires = NULL',
        );

        $byTable = [];

        foreach (self::INDEXES as [$table, $name, $cols, $unique]) {
            if ($this->hasIndex($table, $name) || (! $unique && $this->hasIndexOn($table, $cols))) {
                continue;
            }
            $byTable[$table][] = 'ADD ' . ($unique ? 'UNIQUE ' : '') . 'INDEX `' . $name . '` (`' . implode('`, `', $cols) . '`)';
        }

        // One ALTER per table: one rebuild, not one per index.
        foreach ($byTable as $table => $clauses) {
            $this->db->query('ALTER TABLE `' . $table . '` ' . implode(', ', $clauses));
        }
    }

    public function down()
    {
        $byTable = [];

        foreach (self::INDEXES as [$table, $name]) {
            if ($this->db->tableExists($table, false) && $this->hasIndex($table, $name)) {
                $byTable[$table][] = 'DROP INDEX `' . $name . '`';
            }
        }

        foreach ($byTable as $table => $clauses) {
            $this->db->query('ALTER TABLE `' . $table . '` ' . implode(', ', $clauses));
        }
        if ($this->columnExists('webhook_deliveries', 'ticket_code')) {
            $this->db->query('ALTER TABLE webhook_deliveries DROP COLUMN ticket_code');
        }
    }

    private function hasIndex(string $table, string $name): bool
    {
        return (bool) $this->db->query(
            'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            [$table, $name],
        )->getRowArray();
    }

    /**
     * An existing index whose leading columns are exactly $cols.
     */
    private function hasIndexOn(string $table, array $cols): bool
    {
        $rows = $this->db->query(
            'SELECT INDEX_NAME AS i, COLUMN_NAME AS c FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [$table],
        )->getResultArray();
        $indexes = [];

        foreach ($rows as $r) {
            $indexes[$r['i']][] = $r['c'];
        }

        foreach ($indexes as $indexCols) {
            if (array_slice($indexCols, 0, count($cols)) === $cols) {
                return true;
            }
        }

        return false;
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
