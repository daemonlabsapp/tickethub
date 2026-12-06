<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Migrations\CoreEmailTemplates;
use App\Database\Migrations\ForeignKeys;
use App\Database\Migrations\MissingIndexes;
use App\Database\Migrations\PinCollation;
use App\Database\Migrations\PriorityEnum;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Database\Migration;
use Config\Database;
use RuntimeException;
use Tests\Support\FeatureTestCase;

/**
 * The 2026-12-07 schema migrations on a desk that already has data: they
 * clean up what the keys would refuse, keep deliberate binary collations,
 * and their down() really undoes them.
 *
 * @internal
 */
final class SchemaHardeningMigrationsTest extends FeatureTestCase
{
    /**
     * These tests run migrations or drop tables themselves.
     */
    protected bool $changesSchema = true;

    /**
     * @return list<Migration> in the order they run
     */
    private function migrations(): array
    {
        $forge = Database::forge($this->DBGroup);

        return [
            new CoreEmailTemplates($forge), new PinCollation($forge), new MissingIndexes($forge),
            new ForeignKeys($forge), new PriorityEnum($forge),
        ];
    }

    private function downAll(): void
    {
        foreach (array_reverse($this->migrations()) as $m) {
            $m->down();
        }
        $this->db->resetDataCache();
    }

    private function upAll(): void
    {
        foreach ($this->migrations() as $m) {
            $m->up();
        }
        $this->db->resetDataCache();
    }

    private function foreignKeys(): int
    {
        return (int) $this->db->query(
            'SELECT COUNT(*) AS n FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()',
        )->getRow()->n;
    }

    private function collation(string $table, ?string $column = null): string
    {
        return (string) ($column === null
            ? $this->db->query('SELECT TABLE_COLLATION AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])->getRow()->c
            : $this->db->query('SELECT COLLATION_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column])->getRow()->c);
    }

    /**
     * Make a table (and some of its columns) look like it was created on an
     * older server, whose default utf8mb4 collation tells emoji apart.
     * utf8mb4_unicode_520_ci exists on MySQL and MariaDB alike.
     */
    private function makeOld(string $table, string ...$columns): void
    {
        $old     = 'utf8mb4_unicode_520_ci';
        $clauses = ['DEFAULT CHARACTER SET utf8mb4 COLLATE ' . $old];

        foreach ($columns as $column) {
            $c = $this->db->query(
                'SELECT COLUMN_TYPE AS t, IS_NULLABLE AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$table, $column],
            )->getRow();
            $clauses[] = "MODIFY `{$column}` {$c->t} CHARACTER SET utf8mb4 COLLATE {$old}" . ($c->n === 'YES' ? ' NULL' : ' NOT NULL');
        }
        $this->db->query("ALTER TABLE `{$table}` " . implode(', ', $clauses));
    }

    public function testEveryTableIsUnicodeCiExceptTheDeliberateBinaryColumns(): void
    {
        $other = $this->db->query(
            "SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION <> 'utf8mb4_unicode_ci'",
        )->getResultArray();
        $this->assertSame([], array_column($other, 't'));

        $columns = $this->db->query(
            "SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) AS c FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND COLLATION_NAME IS NOT NULL AND COLLATION_NAME <> 'utf8mb4_unicode_ci' ORDER BY 1",
        )->getResultArray();

        foreach (array_column($columns, 'c') as $c) {
            [$t, $col] = explode('.', $c);
            $this->assertStringEndsWith('_bin', $this->collation($t, $col), "{$c} is neither unicode_ci nor a deliberate binary collation");
        }
        $this->assertSame('utf8mb4_bin', $this->collation('ticket_cc', 'email'));
    }

    public function testKeysAndIndexesAreInPlace(): void
    {
        $this->assertGreaterThanOrEqual(55, $this->foreignKeys());

        $unique = $this->db->query(
            "SELECT NON_UNIQUE AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'remember_selector'",
        )->getRow();
        $this->assertSame('0', (string) $unique->n);

        // NULL selectors (everyone not remembered) do not collide.
        $this->assertGreaterThan(1, $this->db->table('users')->where('remember_selector', null)->countAllResults());

        $this->expectException(DatabaseException::class);
        $this->db->table('users')->where('id', 1)->update(['remember_selector' => 'abc']);
        $this->db->table('users')->where('id', 2)->update(['remember_selector' => 'abc']);
    }

    public function testPriorityIsAnEnumEverywhere(): void
    {
        foreach (['tickets', 'problems', 'ticket_templates', 'routing_rules', 'slas'] as $table) {
            $type = (string) $this->db->query(
                "SELECT COLUMN_TYPE AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'priority'",
                [$table],
            )->getRow()->t;
            $this->assertSame("enum('Urgent','High','Medium','Low')", $type, $table);
        }
    }

    public function testDownThenUpRestoresTheSchemaAndKeepsTheData(): void
    {
        $tickets  = $this->db->table('tickets')->countAllResults();
        $messages = $this->db->table('ticket_messages')->countAllResults();

        $this->downAll();

        $this->assertSame(0, $this->foreignKeys());
        $this->assertFalse($this->db->fieldExists('ticket_code', 'webhook_deliveries'));
        $this->assertSame('utf8mb4_bin', $this->collation('ticket_cc', 'email'), 'down() must not touch binary columns either');
        $this->assertSame(0, $this->db->table('email_templates')->where('trigger_event', 'Ticket created')->countAllResults());
        $this->assertStringStartsWith('varchar', (string) $this->db->query(
            "SELECT COLUMN_TYPE AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'slas' AND COLUMN_NAME = 'priority'",
        )->getRow()->t);

        $this->upAll();

        $this->assertGreaterThanOrEqual(55, $this->foreignKeys());
        $this->assertSame('utf8mb4_unicode_ci', $this->collation('tickets'));
        $this->assertSame('utf8mb4_bin', $this->collation('ticket_cc', 'email'));
        $this->assertSame(1, $this->db->table('email_templates')->where('trigger_event', 'Ticket created')->countAllResults());
        $this->assertSame($tickets, $this->db->table('tickets')->countAllResults());
        $this->assertSame($messages, $this->db->table('ticket_messages')->countAllResults());
    }

    public function testOrphansAreCleanedBeforeTheKeysGoOn(): void
    {
        (new ForeignKeys(Database::forge($this->DBGroup)))->down();
        $now = date('Y-m-d H:i:s');
        $t   = $this->db->table('tickets')->orderBy('id')->get()->getRowArray();

        // A message and a watcher for a ticket that is gone.
        $this->db->table('ticket_messages')->insert(['ticket_id' => 999999, 'kind' => 'note', 'body' => 'orphan', 'created_at' => $now]);
        $this->db->table('ticket_watchers')->insert(['ticket_id' => 999999, 'user_id' => 2, 'created_at' => $now]);
        // A ticket whose group, assignee and requester are gone.
        $this->db->table('tickets')->where('id', $t['id'])->update(['group_id' => 999, 'agent_id' => 998, 'requester_id' => 997, 'problem_id' => 996]);
        // A routing rule to a deleted group; a person in one.
        $this->db->table('routing_rules')->insert(['position' => 1, 'match_type' => 'Source', 'match_value' => 'Phone', 'group_id' => 999, 'active' => 1]);
        $this->db->table('users')->where('id', 9)->update(['group_id' => 999]);

        (new ForeignKeys(Database::forge($this->DBGroup)))->up();

        $this->assertSame(0, $this->db->table('ticket_messages')->where('ticket_id', 999999)->countAllResults());
        $this->assertSame(0, $this->db->table('ticket_watchers')->where('ticket_id', 999999)->countAllResults());
        $this->assertSame(0, $this->db->table('routing_rules')->where('group_id', 999)->countAllResults());
        $this->assertNull($this->db->table('users')->where('id', 9)->get()->getRow()->group_id);

        $fixed = $this->db->table('tickets')->where('id', $t['id'])->get()->getRowArray();
        $this->assertSame('1', (string) $fixed['group_id'], 'moved to the default group');
        $this->assertNull($fixed['agent_id']);
        $this->assertNull($fixed['problem_id']);
        $placeholder = $this->db->table('users')->where('id', $fixed['requester_id'])->get()->getRowArray();
        $this->assertSame('unknown-user@invalid', $placeholder['email']);
        $this->assertSame('0', (string) $placeholder['active']);
        $this->assertGreaterThanOrEqual(55, $this->foreignKeys());
    }

    public function testNamesThatOnlyDifferByAnEmojiAreRenamedNotLost(): void
    {
        $pin = new PinCollation(Database::forge($this->DBGroup));
        $this->makeOld('organizations', 'name');
        $now = date('Y-m-d H:i:s');
        $this->db->table('organizations')->insert(['name' => 'Team 🚀', 'created_at' => $now]);
        $this->db->table('organizations')->insert(['name' => 'Team 🔥', 'created_at' => $now]);

        $pin->up();

        $names = array_column($this->db->table('organizations')->like('name', 'Team', 'after')->orderBy('id')->get()->getResultArray(), 'name');
        $this->assertSame(['Team 🚀', 'Team 🔥 (2)'], $names);
        $this->assertSame('utf8mb4_unicode_ci', $this->collation('organizations', 'name'));
    }

    public function testAnEmailCollisionStopsTheMigrationBeforeAnythingChanges(): void
    {
        $pin = new PinCollation(Database::forge($this->DBGroup));
        $this->makeOld('users', 'email');
        $this->makeOld('tickets', 'subject');
        $before = $this->collation('tickets', 'subject');
        $now    = date('Y-m-d H:i:s');
        $this->db->table('users')->insert(['name' => 'A', 'email' => 'a🚀@example.com', 'password_hash' => 'x', 'created_at' => $now]);
        $this->db->table('users')->insert(['name' => 'B', 'email' => 'a🔥@example.com', 'password_hash' => 'x', 'created_at' => $now]);

        try {
            $pin->up();
            $this->fail('A collision on users.email must stop the migration');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('users', $e->getMessage());
        }
        $this->assertSame($before, $this->collation('tickets', 'subject'), 'nothing may be altered before the check');

        $this->db->table('users')->where('email', 'a🔥@example.com')->delete();
        $pin->up();
        $this->assertSame('utf8mb4_unicode_ci', $this->collation('tickets', 'subject'));
        $this->assertSame('utf8mb4_unicode_ci', $this->collation('users', 'email'));
    }
}
