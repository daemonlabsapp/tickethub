<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;
use Throwable;

/**
 * Every table was created with CHARSET=utf8mb4 and no COLLATE, so each one
 * took whatever the server's default utf8mb4 collation was at the time
 * (utf8mb4_general_ci on older MySQL/MariaDB, utf8mb4_uca1400_ai_ci on
 * MariaDB 11.2+, utf8mb4_0900_ai_ci on MySQL 8), while the connection used
 * utf8mb4_general_ci and Docker utf8mb4_unicode_ci. Comparisons across them
 * ("Illegal mix of collations") and sorting then depended on where the
 * database happened to be created.
 *
 * This pins every table and text column to utf8mb4_unicode_ci, the collation
 * Config\Database now connects with. Binary collations (`*_bin`) are left
 * exactly as they are: those are deliberate (ticket_cc.email must not match
 * accent- or case-variants, see TicketCc) or come from JSON columns.
 *
 * Columns are changed one by one with MODIFY (never CONVERT TO, which would
 * touch the binary columns too, and could make a unique key such as
 * ticket_cc (ticket_id, email) collide halfway through).
 *
 * Unique keys are checked before anything is altered: values that are
 * distinct today but equal under utf8mb4_unicode_ci (accents, case, "ß" and
 * "ss", or two different emoji) would make the ALTER fail. Category and
 * organization names are renamed "Name (2)"; anything else stops the
 * migration with the list of rows to fix, before any table has changed.
 *
 * What each table and column used before is recorded in the settings table,
 * so down() can put it back.
 *
 * Note: on a large database this rebuilds every table; allow for it.
 */
class PinCollation extends Migration
{
    private const TARGET = 'utf8mb4_unicode_ci';
    private const RECORD = 'migration_collation_before';

    /**
     * Unique keys whose collisions are resolved by renaming: [table => column].
     */
    private const RENAMEABLE = ['ticket_categories' => 'name', 'organizations' => 'name'];

    /**
     * @var array<string, string> collation => character set
     */
    private array $charsets = [];

    public function up()
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            return;
        }
        $plan = $this->plan(self::TARGET);
        if ($plan === []) {
            $this->alterDatabaseDefault(self::TARGET);

            return;
        }

        $this->resolveCollisions($plan, self::TARGET);

        // A run that stopped half-way already recorded the tables it had
        // reached; what they used before that is the value to keep.
        $old    = $this->db->table('settings')->where('skey', self::RECORD)->get()->getRowArray();
        $record = array_replace_recursive($plan, $old ? (json_decode((string) $old['svalue'], true) ?: []) : []);
        $this->db->table('settings')->where('skey', self::RECORD)->delete();
        $this->db->table('settings')->insert(['skey' => self::RECORD, 'svalue' => json_encode($record)]);

        foreach ($plan as $table => $p) {
            $this->alterTable($table, array_fill_keys(array_keys($p['columns']), self::TARGET), self::TARGET);
        }
        $this->alterDatabaseDefault(self::TARGET);
    }

    public function down()
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            return;
        }
        $row = $this->db->table('settings')->where('skey', self::RECORD)->get()->getRowArray();
        if (! $row) {
            return;
        }
        $plan = json_decode((string) $row['svalue'], true) ?: [];

        foreach ($plan as $table => $p) {
            if (! $this->db->tableExists($table, false)) {
                continue;
            }
            $this->alterTable($table, (array) ($p['columns'] ?? []), (string) ($p['table'] ?? self::TARGET));
        }
        $this->db->table('settings')->where('skey', self::RECORD)->delete();
    }

    /**
     * Tables and columns that are not on $target yet, with what they use now:
     * [table => ['table' => collation, 'columns' => [column => collation]]].
     */
    private function plan(string $target): array
    {
        $tables = $this->db->query(
            "SELECT TABLE_NAME AS t, TABLE_COLLATION AS c FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME",
        )->getResultArray();
        $columns = $this->db->query(
            'SELECT TABLE_NAME AS t, COLUMN_NAME AS col, COLLATION_NAME AS c FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND COLLATION_NAME IS NOT NULL ORDER BY TABLE_NAME, ORDINAL_POSITION',
        )->getResultArray();

        $plan = [];

        foreach ($tables as $t) {
            $plan[$t['t']] = ['table' => (string) $t['c'], 'columns' => []];
        }

        foreach ($columns as $c) {
            if (! isset($plan[$c['t']]) || $c['c'] === $target || str_ends_with((string) $c['c'], '_bin')) {
                continue;
            }
            $plan[$c['t']]['columns'][$c['col']] = (string) $c['c'];
        }

        return array_filter($plan, static fn ($p) => $p['columns'] !== [] || $p['table'] !== $target);
    }

    /**
     * Fail early (nothing altered yet) if a unique key would collide under
     * $target, after renaming the duplicates that can safely be renamed.
     */
    private function resolveCollisions(array $plan, string $target): void
    {
        $problems = $renames = [];

        foreach ($plan as $table => $p) {
            if ($p['columns'] === []) {
                continue;
            }

            foreach ($this->uniqueKeys($table) as $key => $cols) {
                if (! array_intersect($cols, array_keys($p['columns']))) {
                    continue;
                }
                $dups = $this->duplicates($table, $cols, array_keys($p['columns']), $target);
                if ($dups === []) {
                    continue;
                }
                if (isset(self::RENAMEABLE[$table]) && $cols === [self::RENAMEABLE[$table]]) {
                    $renames[$table] = $cols[0];

                    continue;
                }

                foreach ($dups as $d) {
                    $problems[] = "{$table}.{$key} (" . implode(', ', $cols) . '): ' . json_encode($d, JSON_UNESCAPED_UNICODE);
                }
            }
        }

        if ($problems !== []) {
            throw new RuntimeException(
                'PinCollation: these rows would collide on a unique key under ' . $target
                . '; make them distinct, then run the migration again. Nothing has been changed. '
                . implode('; ', array_slice($problems, 0, 20)),
            );
        }

        foreach ($renames as $table => $col) {
            $this->renameDuplicates($table, $col, $target);
        }
    }

    /**
     * @return array<string, list<string>> unique index name => columns in order
     */
    private function uniqueKeys(string $table): array
    {
        $rows = $this->db->query(
            'SELECT INDEX_NAME AS i, COLUMN_NAME AS c FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND NON_UNIQUE = 0 ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [$table],
        )->getResultArray();
        $keys = [];

        foreach ($rows as $r) {
            $keys[$r['i']][] = $r['c'];
        }

        return $keys;
    }

    private function duplicates(string $table, array $cols, array $changing, string $target): array
    {
        $exprs = array_map(
            fn ($c) => in_array($c, $changing, true)
                ? 'CONVERT(' . $this->q($c) . ' USING utf8mb4) COLLATE ' . $target
                : $this->q($c),
            $cols,
        );
        $notNull = implode(' AND ', array_map(fn ($c) => $this->q($c) . ' IS NOT NULL', $cols));

        return $this->db->query(
            'SELECT ' . implode(', ', array_map(fn ($c) => 'MIN(' . $this->q($c) . ') AS ' . $this->q($c), $cols))
            . ', COUNT(*) AS n FROM ' . $this->q($table) . ' WHERE ' . $notNull
            . ' GROUP BY ' . implode(', ', $exprs) . ' HAVING COUNT(*) > 1 LIMIT 50',
        )->getResultArray();
    }

    /**
     * Keep the oldest row's name; later ones become "Name (2)", "Name (3)"…
     */
    private function renameDuplicates(string $table, string $col, string $target): void
    {
        $max = (int) ($this->db->query(
            'SELECT CHARACTER_MAXIMUM_LENGTH AS m FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $col],
        )->getRowArray()['m'] ?? 40);
        $rows = $this->db->query('SELECT id, ' . $this->q($col) . ' AS v FROM ' . $this->q($table) . ' ORDER BY id')->getResultArray();
        $same = fn (string $a, string $b): bool => (int) ($this->db->query(
            'SELECT (CONVERT(? USING utf8mb4) COLLATE ' . $target . ' = CONVERT(? USING utf8mb4) COLLATE ' . $target . ') AS s',
            [$a, $b],
        )->getRowArray()['s'] ?? 0) === 1;

        $kept = [];

        foreach ($rows as $r) {
            $name  = (string) $r['v'];
            $clash = false;

            foreach ($kept as $k) {
                if ($same($k, $name)) {
                    $clash = true;
                    break;
                }
            }
            if (! $clash) {
                $kept[] = $name;

                continue;
            }

            for ($n = 2;; $n++) {
                $suffix    = ' (' . $n . ')';
                $candidate = mb_substr($name, 0, max(1, $max - mb_strlen($suffix))) . $suffix;
                $taken     = false;

                foreach ($kept as $k) {
                    if ($same($k, $candidate)) {
                        $taken = true;
                        break;
                    }
                }
                if (! $taken) {
                    break;
                }
            }
            $this->db->table($table)->where('id', $r['id'])->update([$col => $candidate]);
            $kept[] = $candidate;
        }
    }

    /**
     * Put $columns (column => collation) and the table default on the given
     * collations, rewriting each column's own definition from SHOW CREATE
     * TABLE so type, nullability, default and comment are kept as they are.
     */
    private function alterTable(string $table, array $columns, string $tableCollation): void
    {
        $defs    = $this->columnDefinitions($table);
        $clauses = ['DEFAULT CHARACTER SET ' . $this->charsetOf($tableCollation) . ' COLLATE ' . $tableCollation];

        foreach ($columns as $col => $collation) {
            if (! isset($defs[$col])) {
                continue;
            }
            $clauses[] = 'MODIFY ' . $this->q($col) . ' ' . $this->withCollation($defs[$col], (string) $collation);
        }
        $this->db->query('ALTER TABLE ' . $this->q($table) . ' ' . implode(', ', $clauses));
    }

    /**
     * @return array<string, string> column => its definition (without the name)
     */
    private function columnDefinitions(string $table): array
    {
        $row = $this->db->query('SHOW CREATE TABLE ' . $this->q($table))->getRowArray();
        $sql = (string) ($row['Create Table'] ?? array_values($row ?? [])[1] ?? '');
        $out = [];

        foreach (preg_split('/\R/', $sql) as $line) {
            if (preg_match('/^\s*`((?:[^`]|``)+)`\s+(.*?),?\s*$/s', $line, $m)) {
                $out[str_replace('``', '`', $m[1])] = $m[2];
            }
        }

        return $out;
    }

    /**
     * "varchar(40) CHARACTER SET x COLLATE y NOT NULL DEFAULT 'a'" with the
     * character set and collation replaced (or added after the type).
     */
    private function withCollation(string $def, string $collation): string
    {
        if (! preg_match("/^(\\w+(?:\\((?:[^()']|'(?:[^'\\\\]|\\\\.|'')*')*\\))?(?:\\s+unsigned)?)(.*)$/is", $def, $m)) {
            throw new RuntimeException('PinCollation: cannot parse column definition: ' . $def);
        }
        $rest = preg_replace('/^(\s+CHARACTER SET \w+)?(\s+COLLATE \w+)?/i', '', $m[2]);

        return $m[1] . ' CHARACTER SET ' . $this->charsetOf($collation) . ' COLLATE ' . $collation . $rest;
    }

    private function charsetOf(string $collation): string
    {
        if (! isset($this->charsets[$collation])) {
            $row = $this->db->query(
                'SELECT CHARACTER_SET_NAME AS c FROM information_schema.COLLATIONS WHERE COLLATION_NAME = ?',
                [$collation],
            )->getRowArray();
            $this->charsets[$collation] = (string) ($row['c'] ?? 'utf8mb4');
        }

        return $this->charsets[$collation];
    }

    /**
     * New tables created without a COLLATE clause follow the database default.
     * Needs ALTER on the database, which a locked-down account may lack; the
     * tables themselves are what matter, so a refusal is only logged.
     */
    private function alterDatabaseDefault(string $collation): void
    {
        try {
            $name = (string) ($this->db->query('SELECT DATABASE() AS d')->getRowArray()['d'] ?? '');
            if ($name !== '') {
                $this->db->query('ALTER DATABASE ' . $this->q($name) . ' CHARACTER SET ' . $this->charsetOf($collation) . ' COLLATE ' . $collation);
            }
        } catch (Throwable $e) {
            log_message('warning', 'PinCollation: could not change the database default collation: {msg}', ['msg' => $e->getMessage()]);
        }
    }

    private function q(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }
}
