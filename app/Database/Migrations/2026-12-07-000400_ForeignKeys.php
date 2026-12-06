<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Foreign keys. Until now nothing in the schema tied a row to what it points
 * at, so a failed or partial delete left conversation, tasks or time entries
 * behind for a ticket that no longer existed, and a group could be deleted
 * out from under its tickets.
 *
 *  - Rows that only exist for a ticket (messages, tasks, watchers, Cc, time,
 *    approvals, links, custom-field values, notifications, automation runs)
 *    go with it: ON DELETE CASCADE. The same for votes of an article,
 *    deliveries of a webhook endpoint, runs of a rule, schedules of a template.
 *  - Optional links are cleared: ON DELETE SET NULL (a ticket's assignee,
 *    problem and change, a problem's KB article, a user's organization…).
 *  - Groups are RESTRICT: a group still used by tickets, people, routing
 *    rules, catalog items, canned responses or templates cannot be deleted
 *    (AdminController::deleteGroup() says what still uses it).
 *  - People are never hard-deleted by the app (they are deactivated or
 *    anonymised); the keys to users keep ids valid and say what should happen.
 *
 * Deliberately without a key:
 *  - audit_log.user_id: the audit trail must never block or lose a write;
 *  - automation_log: a history that also names the ticket by code (a merge
 *    keeps it; deleting or purging a ticket clears it), and its rule_id is an
 *    automation or a routing rule depending on the row's kind;
 *  - groups.hours_id: written as a plain number from the group form, and
 *    business hours are optional;
 *  - tickets.category: a name, kept on the ticket when a category is
 *    deactivated or renamed.
 *
 * Adding a key validates the data, and a large table takes a while: the keys
 * are added with checks off (in place, no table copy) after the cleanup below
 * and the data is checked again straight after.
 *
 * Before any key is added the data is made consistent, because existing
 * installs have had no constraint for a long time:
 *  - rows that only exist for a missing parent are deleted;
 *  - optional references to a missing row are set to NULL;
 *  - a ticket whose group is gone moves to the default group (or the first
 *    group; a "Service Desk" group is created if there are none at all);
 *  - a required reference to a missing person (requester, author, owner…)
 *    points to one inactive placeholder account, "Unknown user";
 *  - a routing rule whose group is gone is removed (it could only misroute).
 * What was done is written to the application log.
 *
 * Column types are made to match the referenced id exactly and every table
 * involved is made InnoDB.
 *
 * down() drops the keys (and the indexes InnoDB created for them); the
 * cleanup itself cannot be undone.
 */
class ForeignKeys extends Migration
{
    /**
     * [child table, column, parent table, ON DELETE, what to do with orphans]
     * Orphans: delete | null | group | user.
     */
    private const KEYS = [
        // Everything that only exists for a ticket.
        ['ticket_messages', 'ticket_id', 'tickets', 'CASCADE', 'delete'],
        ['ticket_tasks', 'ticket_id', 'tickets', 'CASCADE', 'delete'],
        ['ticket_assets', 'ticket_id', 'tickets', 'CASCADE', 'delete'],
        ['ticket_field_values', 'ticket_id', 'tickets', 'CASCADE', 'delete'],
        ['ticket_watchers', 'ticket_id', 'tickets', 'CASCADE', 'delete'],
        ['ticket_cc', 'ticket_id', 'tickets', 'CASCADE', 'delete'],
        ['ticket_time_entries', 'ticket_id', 'tickets', 'CASCADE', 'delete'],
        ['ticket_approvals', 'ticket_id', 'tickets', 'CASCADE', 'delete'],
        ['ticket_links', 'from_id', 'tickets', 'CASCADE', 'delete'],
        ['ticket_links', 'to_id', 'tickets', 'CASCADE', 'delete'],
        ['automation_runs', 'ticket_id', 'tickets', 'CASCADE', 'delete'],
        ['notifications', 'ticket_id', 'tickets', 'CASCADE', 'delete'],

        // Other owned rows.
        ['ticket_assets', 'asset_id', 'assets', 'CASCADE', 'delete'],
        ['ticket_field_values', 'field_id', 'ticket_fields', 'CASCADE', 'delete'],
        ['automation_runs', 'rule_id', 'automations', 'CASCADE', 'delete'],
        ['article_votes', 'article_id', 'articles', 'CASCADE', 'delete'],
        ['recurring_tickets', 'template_id', 'ticket_templates', 'CASCADE', 'delete'],
        ['webhook_deliveries', 'endpoint_id', 'webhook_endpoints', 'CASCADE', 'delete'],

        // Optional links.
        ['tickets', 'problem_id', 'problems', 'SET NULL', 'null'],
        ['tickets', 'change_id', 'changes', 'SET NULL', 'null'],
        ['problems', 'kb_article_id', 'articles', 'SET NULL', 'null'],
        ['users', 'org_id', 'organizations', 'SET NULL', 'null'],

        // Groups: refuse the delete while anything uses the group.
        ['tickets', 'group_id', 'groups', 'RESTRICT', 'group'],
        ['users', 'group_id', 'groups', 'RESTRICT', 'null'],
        ['routing_rules', 'group_id', 'groups', 'RESTRICT', 'delete'],
        ['catalog_items', 'group_id', 'groups', 'RESTRICT', 'null'],
        ['canned_responses', 'group_id', 'groups', 'RESTRICT', 'null'],
        ['ticket_templates', 'group_id', 'groups', 'RESTRICT', 'null'],

        // People.
        ['tickets', 'requester_id', 'users', 'RESTRICT', 'user'],
        ['tickets', 'agent_id', 'users', 'SET NULL', 'null'],
        ['ticket_messages', 'user_id', 'users', 'SET NULL', 'null'],
        ['ticket_tasks', 'owner_id', 'users', 'SET NULL', 'null'],
        ['ticket_watchers', 'user_id', 'users', 'CASCADE', 'delete'],
        ['ticket_watchers', 'added_by', 'users', 'SET NULL', 'null'],
        ['ticket_cc', 'user_id', 'users', 'SET NULL', 'null'],
        ['ticket_cc', 'added_by', 'users', 'SET NULL', 'null'],
        ['ticket_time_entries', 'user_id', 'users', 'RESTRICT', 'user'],
        ['ticket_approvals', 'requested_by', 'users', 'SET NULL', 'null'],
        ['ticket_approvals', 'decided_by', 'users', 'SET NULL', 'null'],
        ['ticket_links', 'created_by', 'users', 'SET NULL', 'null'],
        ['notifications', 'user_id', 'users', 'CASCADE', 'delete'],
        ['api_tokens', 'user_id', 'users', 'CASCADE', 'delete'],
        ['saved_views', 'user_id', 'users', 'CASCADE', 'delete'],
        ['user_notification_prefs', 'user_id', 'users', 'CASCADE', 'delete'],
        ['article_votes', 'user_id', 'users', 'CASCADE', 'delete'],
        ['canned_responses', 'owner_id', 'users', 'CASCADE', 'delete'],
        ['assets', 'user_id', 'users', 'SET NULL', 'null'],
        ['routing_rules', 'agent_id', 'users', 'SET NULL', 'null'],
        ['ticket_templates', 'agent_id', 'users', 'SET NULL', 'null'],
        ['ticket_templates', 'created_by', 'users', 'SET NULL', 'null'],
        ['recurring_tickets', 'requester_id', 'users', 'RESTRICT', 'user'],
        ['articles', 'author_id', 'users', 'RESTRICT', 'user'],
        ['changes', 'owner_id', 'users', 'RESTRICT', 'user'],
        ['problems', 'owner_id', 'users', 'RESTRICT', 'user'],
        ['announcements', 'user_id', 'users', 'RESTRICT', 'user'],
    ];

    private ?int $placeholderUser = null;

    public function up()
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            return;
        }
        $columns = $this->columns();
        $keys    = array_values(array_filter(
            self::KEYS,
            static fn ($k) => isset($columns[$k[0]][$k[1]], $columns[$k[2]]['id']),
        ));

        $engines = $this->engines();

        foreach (array_unique(array_merge(array_column($keys, 0), array_column($keys, 2))) as $table) {
            if (strcasecmp($engines[$table] ?? 'InnoDB', 'InnoDB') !== 0) {
                $this->db->query('ALTER TABLE `' . $table . '` ENGINE=InnoDB');
                log_message('notice', 'ForeignKeys: converted {t} to InnoDB', ['t' => $table]);
            }
        }

        $this->fixDefaultGroup();

        $counts = $this->orphanCounts($keys);

        foreach ($keys as $i => [$child, $col, $parent, , $orphans]) {
            $this->matchType($child, $col, $columns[$child][$col], $columns[$parent]['id']);
            if ($counts[$i] > 0) {
                $this->cleanOrphans($child, $col, $parent, $orphans);
            }
        }

        // One ALTER per table. The data was checked just above, so the keys
        // are added with checks off (InnoDB then adds them in place instead of
        // copying each table) and verified again straight after.
        $existing = $this->constraints();
        $byTable  = [];

        foreach ($keys as [$child, $col, $parent, $onDelete]) {
            $name = self::keyName($child, $col);
            if (! isset($existing[$child][$name])) {
                $byTable[$child][] = 'ADD CONSTRAINT `' . $name . '` FOREIGN KEY (`' . $col . '`) REFERENCES `' . $parent . '` (`id`) ON DELETE ' . $onDelete;
            }
        }
        $this->db->query('SET foreign_key_checks = 0');

        try {
            foreach ($byTable as $table => $clauses) {
                $this->db->query('ALTER TABLE `' . $table . '` ' . implode(', ', $clauses));
            }
        } finally {
            $this->db->query('SET foreign_key_checks = 1');
        }

        foreach ($this->orphanCounts($keys) as $i => $n) {
            if ($n > 0) {
                [$child, $col, $parent] = $keys[$i];

                throw new RuntimeException("ForeignKeys: {$child}.{$col} gained rows pointing at a missing {$parent} row while the keys were added; run the migration again.");
            }
        }
    }

    public function down()
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            return;
        }
        $existing = $this->constraints();
        $drops    = [];

        foreach (self::KEYS as [$child, $col]) {
            $name = self::keyName($child, $col);
            if (isset($existing[$child][$name])) {
                $drops[$child][] = $name;
            }
        }

        // InnoDB names the index it creates for a key after the key; both go
        // in the same statement, one per table.
        $indexes = $this->indexNames();

        foreach ($drops as $table => $names) {
            $clauses = [];

            foreach ($names as $n) {
                $clauses[] = 'DROP FOREIGN KEY `' . $n . '`';
                if (isset($indexes[$table][$n])) {
                    $clauses[] = 'DROP INDEX `' . $n . '`';
                }
            }
            $this->db->query('ALTER TABLE `' . $table . '` ' . implode(', ', $clauses));
        }
    }

    private static function keyName(string $table, string $col): string
    {
        return substr('fk_' . $table . '_' . $col, 0, 64);
    }

    /**
     * @return array<string, array<string, array{type: string, nullable: bool}>>
     */
    private function columns(): array
    {
        $out = [];

        foreach ($this->db->query(
            'SELECT TABLE_NAME AS t, COLUMN_NAME AS c, COLUMN_TYPE AS ty, IS_NULLABLE AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()',
        )->getResultArray() as $r) {
            $out[$r['t']][$r['c']] = ['type' => (string) $r['ty'], 'nullable' => $r['n'] === 'YES'];
        }

        return $out;
    }

    /**
     * @return array<string, string> table => engine
     */
    private function engines(): array
    {
        $rows = $this->db->query(
            "SELECT TABLE_NAME AS t, ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'",
        )->getResultArray();

        return array_column($rows, 'e', 't');
    }

    /**
     * @return array<string, array<string, true>> table => foreign key names
     */
    private function constraints(): array
    {
        $out = [];

        foreach ($this->db->query(
            'SELECT TABLE_NAME AS t, CONSTRAINT_NAME AS c FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()',
        )->getResultArray() as $r) {
            $out[$r['t']][$r['c']] = true;
        }

        return $out;
    }

    /**
     * A key needs the column to be exactly the referenced id's type
     * (INT UNSIGNED throughout today; an install altered by hand may differ).
     */
    private function matchType(string $child, string $col, array $have, array $want): void
    {
        if (strcasecmp(self::bareType($want['type']), self::bareType($have['type'])) === 0) {
            return;
        }
        $this->db->query('ALTER TABLE `' . $child . '` MODIFY `' . $col . '` ' . $want['type'] . ($have['nullable'] ? ' NULL' : ' NOT NULL'));
        log_message('notice', 'ForeignKeys: {t}.{c} changed from {from} to {to}', ['t' => $child, 'c' => $col, 'from' => $have['type'], 'to' => $want['type']]);
    }

    /**
     * "int(10) unsigned" and "int unsigned" (MySQL 8 drops display widths) are the same type.
     */
    private static function bareType(string $type): string
    {
        return strtolower(trim((string) preg_replace('/\(\d+\)/', '', $type)));
    }

    private function orphans(string $child, string $col, string $parent): int
    {
        return (int) ($this->db->query(
            'SELECT COUNT(*) AS n FROM `' . $child . '` c LEFT JOIN `' . $parent . '` p ON p.`id` = c.`' . $col . '`'
            . ' WHERE c.`' . $col . '` IS NOT NULL AND p.`id` IS NULL',
        )->getRowArray()['n'] ?? 0);
    }

    /**
     * Orphan counts for every key in one round trip.
     *
     * @param list<array{0: string, 1: string, 2: string}> $keys
     *
     * @return list<int> in the order of $keys
     */
    private function orphanCounts(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $parts = [];

        foreach ($keys as $i => [$child, $col, $parent]) {
            $parts[] = 'SELECT ' . (int) $i . ' AS i, COUNT(*) AS n FROM `' . $child . '` c LEFT JOIN `' . $parent . '` p ON p.`id` = c.`' . $col . '`'
                . ' WHERE c.`' . $col . '` IS NOT NULL AND p.`id` IS NULL';
        }
        $counts = array_fill(0, count($keys), 0);

        foreach ($this->db->query(implode(' UNION ALL ', $parts))->getResultArray() as $r) {
            $counts[(int) $r['i']] = (int) $r['n'];
        }

        return $counts;
    }

    private function cleanOrphans(string $child, string $col, string $parent, string $action): void
    {
        $n = $this->orphans($child, $col, $parent);
        if ($n === 0) {
            return;
        }
        $where = 'c.`' . $col . '` IS NOT NULL AND p.`id` IS NULL';
        $from  = '`' . $child . '` c LEFT JOIN `' . $parent . '` p ON p.`id` = c.`' . $col . '`';

        switch ($action) {
            case 'delete':
                $this->db->query('DELETE c FROM ' . $from . ' WHERE ' . $where);
                break;

            case 'null':
                $this->db->query('UPDATE ' . $from . ' SET c.`' . $col . '` = NULL WHERE ' . $where);
                break;

            case 'group':
                $this->db->query('UPDATE ' . $from . ' SET c.`' . $col . '` = ? WHERE ' . $where, [$this->fallbackGroup()]);
                break;

            case 'user':
                $this->db->query('UPDATE ' . $from . ' SET c.`' . $col . '` = ? WHERE ' . $where, [$this->placeholderUser()]);
                break;
        }
        log_message('notice', 'ForeignKeys: {n} row(s) of {t}.{c} pointed at a missing {p} row ({a})', [
            'n' => $n, 't' => $child, 'c' => $col, 'p' => $parent, 'a' => $action,
        ]);
    }

    /**
     * The "default team" setting must name a group that exists, or tickets
     * routed by fallback could not be stored once the key is in place.
     */
    private function fixDefaultGroup(): void
    {
        $row = $this->db->table('settings')->where('skey', 'default_group_id')->get()->getRowArray();
        $id  = (int) ($row['svalue'] ?? 0);
        if ($id > 0 && $this->db->table('groups')->where('id', $id)->countAllResults() > 0) {
            return;
        }
        $first = $this->db->table('groups')->select('id')->orderBy('id')->limit(1)->get()->getRowArray();
        if (! $first) {
            return; // a new install: the first group created becomes id 1
        }
        if ($row) {
            $this->db->table('settings')->where('skey', 'default_group_id')->update(['svalue' => (string) $first['id']]);
        } else {
            $this->db->table('settings')->insert(['skey' => 'default_group_id', 'svalue' => (string) $first['id']]);
        }
    }

    private function fallbackGroup(): int
    {
        $this->fixDefaultGroup();
        $row = $this->db->table('settings')->where('skey', 'default_group_id')->get()->getRowArray();
        $id  = (int) ($row['svalue'] ?? 0);
        if ($id > 0 && $this->db->table('groups')->where('id', $id)->countAllResults() > 0) {
            return $id;
        }
        $this->db->table('groups')->insert(['name' => 'Service Desk', 'description' => 'Created while repairing tickets whose group no longer existed']);
        $id = (int) $this->db->insertID();
        $this->fixDefaultGroup();

        return $id;
    }

    /**
     * One inactive account that required references to a person who no
     * longer exists can point at. It cannot sign in (random password, no SSO
     * binding, inactive).
     */
    private function placeholderUser(): int
    {
        if ($this->placeholderUser !== null) {
            return $this->placeholderUser;
        }
        $email = 'unknown-user@invalid';
        $row   = $this->db->table('users')->select('id')->where('email', $email)->get()->getRowArray();
        if (! $row) {
            $now = date('Y-m-d H:i:s');
            $this->db->table('users')->insert([
                'name'          => 'Unknown user', 'email' => $email,
                'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                'role'          => 'Requester', 'active' => 0, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $row = ['id' => $this->db->insertID()];
        }

        return $this->placeholderUser = (int) $row['id'];
    }

    /**
     * @return array<string, array<string, true>> table => index names starting "fk_"
     */
    private function indexNames(): array
    {
        $out = [];

        foreach ($this->db->query(
            "SELECT DISTINCT TABLE_NAME AS t, INDEX_NAME AS i FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND INDEX_NAME LIKE 'fk!_%' ESCAPE '!'",
        )->getResultArray() as $r) {
            $out[$r['t']][$r['i']] = true;
        }

        return $out;
    }
}
