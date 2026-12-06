<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\Settings;
use App\Libraries\TicketIntake;
use App\Libraries\Webhooks;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Tests\Support\FeatureTestCase;
use Throwable;

/**
 * Deletes and creates are all-or-nothing, the foreign keys hold, and the
 * LIKE searches find what was typed (apostrophes, underscores).
 *
 * @internal
 */
final class DataIntegrityTest extends FeatureTestCase
{
    private const ADMIN = 1;

    /**
     * Child tables of a ticket and their ticket column.
     */
    private const CHILDREN = [
        'ticket_messages'     => 'ticket_id', 'ticket_tasks' => 'ticket_id', 'ticket_assets' => 'ticket_id',
        'ticket_field_values' => 'ticket_id', 'ticket_watchers' => 'ticket_id', 'ticket_cc' => 'ticket_id',
        'ticket_time_entries' => 'ticket_id', 'ticket_approvals' => 'ticket_id', 'notifications' => 'ticket_id',
        'automation_runs'     => 'ticket_id', 'automation_log' => 'ticket_id', 'ticket_links' => 'from_id',
    ];

    private function admin(): array
    {
        return $this->sessionFor(self::ADMIN);
    }

    /**
     * A seeded ticket with at least one row in every child table.
     */
    private function ticketWithEverything(): array
    {
        $t     = $this->db->table('tickets')->orderBy('id')->get()->getRowArray();
        $other = $this->db->table('tickets')->where('id !=', $t['id'])->orderBy('id')->get()->getRowArray();
        $id    = (int) $t['id'];
        $now   = date('Y-m-d H:i:s');
        $field = (int) $this->db->table('ticket_fields')->select('id')->get()->getRow()->id;
        $rule  = (int) $this->db->table('automations')->select('id')->get()->getRow()->id;
        $asset = (int) $this->db->table('assets')->select('id')->get()->getRow()->id;

        $this->db->table('ticket_tasks')->insert(['ticket_id' => $id, 'title' => 'Check', 'done' => 0]);
        $this->db->table('ticket_assets')->ignore(true)->insert(['ticket_id' => $id, 'asset_id' => $asset]);
        $this->db->table('ticket_field_values')->insert(['ticket_id' => $id, 'field_id' => $field, 'value' => 'x']);
        $this->db->table('ticket_watchers')->insert(['ticket_id' => $id, 'user_id' => 3, 'created_at' => $now]);
        $this->db->table('ticket_cc')->insert(['ticket_id' => $id, 'email' => 'cc@example.com', 'created_at' => $now]);
        $this->db->table('ticket_time_entries')->insert(['ticket_id' => $id, 'user_id' => 2, 'minutes' => 5, 'spent_on' => date('Y-m-d'), 'created_at' => $now]);
        $this->db->table('ticket_approvals')->insert(['ticket_id' => $id, 'required_of' => 'Manager', 'created_at' => $now]);
        $this->db->table('notifications')->insert(['user_id' => 2, 'ticket_id' => $id, 'kind' => 'reply', 'title' => 'x', 'created_at' => $now]);
        $this->db->table('automation_runs')->insert(['rule_id' => $rule, 'ticket_id' => $id, 'created_at' => $now]);
        $this->db->table('automation_log')->insert(['rule_name' => 'r', 'ticket_id' => $id, 'ticket_code' => $t['code'], 'created_at' => $now]);
        $this->db->table('ticket_links')->insert(['from_id' => $id, 'to_id' => (int) $other['id'], 'created_at' => $now]);

        foreach (self::CHILDREN as $table => $col) {
            $this->assertGreaterThan(0, $this->db->table($table)->where($col, $id)->countAllResults(), "setup: {$table}");
        }

        return $t;
    }

    // ---------------------------------------------------------------- delete

    public function testDeletingATicketRemovesEverythingThatBelongsToIt(): void
    {
        $t = $this->ticketWithEverything();

        $this->postForm('app/tickets/' . $t['code'] . '/delete', [], $this->admin());

        $this->assertSame(0, $this->db->table('tickets')->where('id', $t['id'])->countAllResults());

        foreach (self::CHILDREN as $table => $col) {
            $this->assertSame(0, $this->db->table($table)->where($col, $t['id'])->countAllResults(), "{$table} left behind");
        }
        $this->assertSame(0, $this->db->table('ticket_links')->where('to_id', $t['id'])->countAllResults());
        $this->assertSame(1, $this->db->table('audit_log')->where('action', 'ticket.deleted')->like('detail', $t['code'])->countAllResults());
    }

    public function testADeleteThatFailsPartWayLeavesTheTicketWhole(): void
    {
        $t      = $this->ticketWithEverything();
        $before = [];

        foreach (self::CHILDREN as $table => $col) {
            $before[$table] = $this->db->table($table)->where($col, $t['id'])->countAllResults();
        }
        // automation_log is cleared last, after the conversation, tasks and
        // the rest: make that step fail.
        $this->db->query('RENAME TABLE automation_log TO automation_log_gone');

        try {
            $this->postForm('app/tickets/' . $t['code'] . '/delete', [], $this->admin());
        } catch (Throwable $e) {
            // the request fails; what matters is what is left
        } finally {
            $this->db->query('RENAME TABLE automation_log_gone TO automation_log');
        }

        $this->assertSame(1, $this->db->table('tickets')->where('id', $t['id'])->countAllResults(), 'ticket deleted despite the failure');

        foreach ($before as $table => $n) {
            $this->assertSame($n, $this->db->table($table)->where(self::CHILDREN[$table], $t['id'])->countAllResults(), "{$table} rows lost");
        }
        $this->assertSame(0, $this->db->table('audit_log')->where('action', 'ticket.deleted')->countAllResults(), 'a delete that did not happen is not audited');
    }

    // ---------------------------------------------------------------- create

    public function testACreateThatFailsPartWayLeavesNothingAndSendsNothing(): void
    {
        $tickets       = $this->db->table('tickets')->countAllResults();
        $messages      = $this->db->table('ticket_messages')->countAllResults();
        $notifications = $this->db->table('notifications')->countAllResults();
        $code          = TicketIntake::nextTicketCode('Incident');

        // A routed ticket writes its routing log last, after the description
        // and the system notes.
        $this->db->query('RENAME TABLE automation_log TO automation_log_gone');

        try {
            (new TicketIntake(self::ADMIN))->create([
                'subject'  => 'Printer on fire', 'body' => 'Smoke everywhere', 'requester_id' => 7,
                'agent_id' => 3, 'category' => 'Printing', 'source' => 'Portal',
            ]);
            $this->fail('create() should have failed');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString('automation_log', $e->getMessage());
        } finally {
            $this->db->query('RENAME TABLE automation_log_gone TO automation_log');
        }

        $this->assertSame($tickets, $this->db->table('tickets')->countAllResults(), 'ticket row left behind');
        $this->assertSame(0, $this->db->table('tickets')->where('code', $code)->countAllResults());
        $this->assertSame($messages, $this->db->table('ticket_messages')->countAllResults(), 'description left behind');
        $this->assertSame($notifications, $this->db->table('notifications')->countAllResults(), 'assignee told about a ticket that does not exist');
        $this->assertSame(0, (int) $this->db->transDepth, 'transaction left open');

        // And the next one goes through normally, with the same code.
        $t = (new TicketIntake(self::ADMIN))->create([
            'subject' => 'Printer on fire', 'body' => 'Smoke everywhere', 'requester_id' => 7, 'agent_id' => 3, 'category' => 'Printing',
        ]);
        $this->assertSame($code, $t['code']);
        $this->assertSame(1, $this->db->table('ticket_messages')->where('ticket_id', $t['id'])->where('kind', 'description')->countAllResults());
        $this->assertSame(1, $this->db->table('notifications')->where('ticket_id', $t['id'])->where('user_id', 3)->countAllResults());
    }

    public function testFallbackRoutingToAMissingGroupUsesTheFirstGroup(): void
    {
        $this->db->table('routing_rules')->emptyTable();
        $this->db->table('settings')->where('skey', 'default_group_id')->update(['svalue' => '999']);
        Settings::flush();

        $t = (new TicketIntake(self::ADMIN))->create(['subject' => 'Lost', 'body' => 'Where am I', 'requester_id' => 7]);

        $this->assertSame(1, (int) $this->db->table('tickets')->where('id', $t['id'])->get()->getRow()->group_id);
    }

    // ---------------------------------------------------------------- keys

    public function testTheDatabaseRefusesOrphans(): void
    {
        $this->expectException(DatabaseException::class);
        $this->db->table('ticket_messages')->insert(['ticket_id' => 999999, 'kind' => 'note', 'body' => 'x', 'created_at' => date('Y-m-d H:i:s')]);
    }

    public function testAGroupInUseCannotBeDeletedEvenDirectly(): void
    {
        $this->expectException(DatabaseException::class);
        $this->db->table('groups')->where('id', 2)->delete();
    }

    // ---------------------------------------------------------------- groups

    public function testDeleteGroupSaysWhatStillUsesIt(): void
    {
        $this->postForm('app/admin/groups/2/delete', [], $this->admin());

        $this->assertSame(1, $this->db->table('groups')->where('id', 2)->countAllResults());
        $msg = $_SESSION['toast']['msg'] ?? '';
        $this->assertStringContainsString('ticket', $msg);
        $this->assertStringContainsString('routing rule', $msg);
    }

    public function testDeleteGroupRefusesAGroupOnlyARuleOrTheDefaultUses(): void
    {
        $this->db->table('groups')->insert(['name' => 'Empty', 'description' => '', 'hours_id' => 1]);
        $g = (int) $this->db->insertID();

        $this->db->table('catalog_items')->where('id', 1)->update(['group_id' => $g]);
        $this->postForm('app/admin/groups/' . $g . '/delete', [], $this->admin());
        $this->assertSame(1, $this->db->table('groups')->where('id', $g)->countAllResults());
        $this->assertStringContainsString('catalog item', $_SESSION['toast']['msg'] ?? '');

        $this->db->table('catalog_items')->where('id', 1)->update(['group_id' => null]);
        $this->db->table('settings')->where('skey', 'default_group_id')->update(['svalue' => (string) $g]);
        Settings::flush();
        $this->postForm('app/admin/groups/' . $g . '/delete', [], $this->admin());
        $this->assertSame(1, $this->db->table('groups')->where('id', $g)->countAllResults());
        $this->assertStringContainsString('default team', $_SESSION['toast']['msg'] ?? '');

        $this->db->table('settings')->where('skey', 'default_group_id')->update(['svalue' => '1']);
        Settings::flush();
        $this->postForm('app/admin/groups/' . $g . '/delete', [], $this->admin());
        $this->assertSame(0, $this->db->table('groups')->where('id', $g)->countAllResults());
    }

    // ------------------------------------------------------------------- KB

    public function testDeletingAnArticleClearsItsVotesAndProblemLinks(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('article_votes')->insert(['article_id' => 1, 'user_id' => 7, 'vote' => 'up', 'created_at' => $now]);
        $this->db->table('problems')->where('id', 1)->update(['kb_article_id' => 1]);

        $this->postForm('app/kb/1/delete', [], $this->admin());

        $this->assertSame(0, $this->db->table('articles')->where('id', 1)->countAllResults());
        $this->assertSame(0, $this->db->table('article_votes')->where('article_id', 1)->countAllResults());
        $this->assertNull($this->db->table('problems')->where('id', 1)->get()->getRow()->kb_article_id);
    }

    // ---------------------------------------------------------------- LIKE

    public function testSearchFindsRequestersAndDescriptionsWithAnApostrophe(): void
    {
        $t = $this->db->table('tickets')->where('requester_id', 8)->orderBy('id')->get()->getRowArray();
        $this->db->table('users')->where('id', 8)->update(['name' => "Camille O'Roy"]);

        $page = (string) $this->withSession($this->admin())->get('app/tickets?view=every&q=' . rawurlencode("O'Roy"))->response()->getBody();
        $this->assertStringContainsString($t['code'], $page, 'requester name with an apostrophe');

        $other = $this->db->table('tickets')->where('requester_id !=', 8)->orderBy('id')->get()->getRowArray();
        $this->db->table('ticket_messages')->where('ticket_id', $other['id'])->where('kind', 'description')
            ->update(['body' => "The printer can't find the tray"]);

        $page = (string) $this->withSession($this->admin())->get('app/tickets?view=every&q=' . rawurlencode("can't find the tray"))->response()->getBody();
        $this->assertStringContainsString($other['code'], $page, 'description with an apostrophe');
    }

    public function testSearchTreatsUnderscoreAndPercentLiterally(): void
    {
        $t = $this->db->table('tickets')->orderBy('id')->get()->getRowArray();
        $this->db->table('tickets')->where('id', $t['id'])->update(['subject' => 'Disk at 100% on build_01']);

        $page = (string) $this->withSession($this->admin())->get('app/tickets?view=every&q=' . rawurlencode('100% on build_01'))->response()->getBody();
        $this->assertStringContainsString($t['code'], $page);

        $page = (string) $this->withSession($this->admin())->get('app/tickets?view=every&q=' . rawurlencode('100% on buildx01'))->response()->getBody();
        $this->assertStringNotContainsString($t['code'], $page);
    }

    public function testAnonymiseScrubsAnEmailWithAnUnderscore(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('users')->insert([
            'name'   => 'Jo Smith', 'email' => 'jo_smith@example.com', 'password_hash' => 'x', 'role' => 'Requester',
            'active' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $id = (int) $this->db->insertID();
        $this->db->table('audit_log')->insert(['user_id' => self::ADMIN, 'action' => 'admin.person_added', 'detail' => 'jo_smith@example.com', 'created_at' => $now]);
        $this->db->table('webhook_endpoints')->insert(['name' => 'hook', 'url' => 'https://example.com/h', 'secret' => 's', 'events' => '["*"]', 'created_at' => $now]);
        $this->db->table('webhook_deliveries')->insert([
            'endpoint_id' => (int) $this->db->insertID(), 'event' => 'ticket.created',
            'payload'     => '{"data":{"ticket":{"requester":{"name":"Jo Smith","email":"jo_smith@example.com"}}}}', 'created_at' => $now,
        ]);

        $this->postForm('app/admin/people/' . $id . '/anonymize', [], $this->admin());

        $this->assertSame('deleted-' . $id . '@invalid', $this->db->table('users')->where('id', $id)->get()->getRow()->email);
        $this->assertSame(0, $this->db->table('audit_log')->like('detail', 'smith')->countAllResults(), 'audit log still names them');
        $payload = (string) $this->db->table('webhook_deliveries')->get()->getRow()->payload;
        $this->assertStringNotContainsString('jo_smith', $payload);
        $this->assertStringNotContainsString('Jo Smith', $payload);
        $this->assertStringContainsString('deleted-' . $id . '@invalid', $payload);
    }

    // ------------------------------------------------------------- webhooks

    public function testRecentlySentLooksUpByTicketCode(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('webhook_endpoints')->insert(['name' => 'hook', 'url' => 'https://example.com/h', 'secret' => 's', 'events' => '["*"]', 'created_at' => $now]);
        $this->db->table('webhook_deliveries')->insert([
            'endpoint_id' => (int) $this->db->insertID(), 'event' => 'ticket.resolved', 'ticket_code' => 'INC-1',
            'payload'     => '{}', 'created_at' => $now,
        ]);

        $this->assertTrue(Webhooks::recentlySent('ticket.resolved', 'INC-1'));
        $this->assertFalse(Webhooks::recentlySent('ticket.resolved', 'INC-2'));
        $this->assertFalse(Webhooks::recentlySent('ticket.closed', 'INC-1'));
    }
}
