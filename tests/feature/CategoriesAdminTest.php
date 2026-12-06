<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\Categories;
use App\Libraries\TicketValues;
use Tests\Support\FeatureTestCase;

/**
 * Admin → Ticket setup → Categories: add, rename (tickets, routing rules and
 * automation conditions follow), deactivate (tickets keep it, new tickets
 * cannot use it), and delete refused while tickets use the category.
 *
 * Fixtures: Maya id 1 Administrator; the TicketCategories migration seeds the
 * eight built-in categories; TicketHubSeeder has Network and Hardware tickets.
 *
 * @internal
 */
final class CategoriesAdminTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Categories::flush();
    }

    protected function tearDown(): void
    {
        // The list is cached per process; the next test gets a fresh database.
        Categories::flush();
        parent::tearDown();
    }

    private function maya(): array
    {
        return $this->sessionFor(1);
    }

    private function category(string $name): ?array
    {
        return $this->db->table('ticket_categories')->where('name', $name)->get()->getRowArray() ?: null;
    }

    private function audits(string $action): int
    {
        return $this->db->table('audit_log')->where('action', $action)->countAllResults();
    }

    public function testAdminAddsACategoryAtTheEnd(): void
    {
        $max = (int) $this->db->query('SELECT MAX(position) AS m FROM ticket_categories')->getRowArray()['m'];

        $this->postForm('app/admin/categories', ['name' => '  Telephony '], $this->maya())->assertRedirectTo('/app/admin/categories');

        $row = $this->category('Telephony');
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row['active']);
        $this->assertGreaterThan($max, (int) $row['position']);
        $this->assertContains('Telephony', th_categories());
        $this->assertSame(1, $this->audits('admin.category_added'));

        // Same name in another case is refused (unique, case-insensitive).
        $this->postForm('app/admin/categories', ['name' => 'telephony'], $this->maya());
        $this->assertSame(1, $this->db->table('ticket_categories')->where('name', 'Telephony')->countAllResults());
        // So is a name with markup in it.
        $this->postForm('app/admin/categories', ['name' => '<script>x</script>'], $this->maya());
        $this->assertSame(0, $this->db->table('ticket_categories')->like('name', 'script')->countAllResults());
    }

    public function testAgentsCannotManageCategories(): void
    {
        $priya = $this->sessionFor((int) $this->userByEmail('priya.raman@tickethub.co')['id']);

        $this->postForm('app/admin/categories', ['name' => 'Telephony'], $priya);

        $this->assertNull($this->category('Telephony'));
    }

    public function testRenameUpdatesTicketsRoutingAndAutomations(): void
    {
        $networkTickets = $this->db->table('tickets')->where('category', 'Network')->countAllResults();
        $this->assertGreaterThan(0, $networkTickets, 'Seeded Network tickets missing');
        $this->db->table('routing_rules')->insert(['position' => 5, 'match_type' => 'Category', 'match_value' => 'Network', 'group_id' => 2, 'active' => 1]);
        $this->db->table('routing_rules')->insert(['position' => 6, 'match_type' => 'Subject contains', 'match_value' => 'Network', 'group_id' => 2, 'active' => 1]);
        $this->db->table('automations')->insert([
            'name'       => 'Network to NOC', 'when_event' => 'Ticket is created', 'runs' => 0, 'active' => 1,
            'conditions' => json_encode([['field' => 'category', 'op' => 'equals', 'value' => 'Network']]),
            'actions'    => json_encode([['type' => 'add_tag', 'value' => 'noc']]),
        ]);
        $id = (int) $this->category('Network')['id'];

        $this->postForm('app/admin/categories/' . $id . '/rename', ['name' => 'Networking'], $this->maya())->assertRedirectTo('/app/admin/categories');

        $this->assertNull($this->category('Network'));
        $this->assertSame($id, (int) $this->category('Networking')['id']);
        $this->assertSame(0, $this->db->table('tickets')->where('category', 'Network')->countAllResults());
        $this->assertSame($networkTickets, $this->db->table('tickets')->where('category', 'Networking')->countAllResults());
        $this->assertSame(0, $this->db->table('routing_rules')->where('match_type', 'Category')->where('match_value', 'Network')->countAllResults());
        $this->assertGreaterThanOrEqual(1, $this->db->table('routing_rules')->where('match_type', 'Category')->where('match_value', 'Networking')->countAllResults());
        $this->assertSame(1, $this->db->table('routing_rules')->where('match_type', 'Subject contains')->where('match_value', 'Network')->countAllResults(), 'only category rules are renamed');
        $auto = $this->db->table('automations')->where('name', 'Network to NOC')->get()->getRowArray();
        $this->assertSame('Networking', json_decode($auto['conditions'], true)[0]['value']);
        $this->assertSame(1, $this->audits('admin.category_renamed'));
    }

    public function testRenamingTheDefaultCategoryKeepsItTheDefault(): void
    {
        $id = (int) $this->category('Software')['id'];

        $this->postForm('app/admin/categories/' . $id . '/rename', ['name' => 'Applications'], $this->maya());

        $this->assertSame('Applications', TicketValues::defaultCategory());
    }

    public function testDeactivatedCategoryStaysOnTicketsButNotForNewOnes(): void
    {
        $hardware = $this->db->table('tickets')->where('category', 'Hardware')->countAllResults();
        $this->assertGreaterThan(0, $hardware, 'Seeded Hardware tickets missing');
        $id = (int) $this->category('Hardware')['id'];

        $this->postForm('app/admin/categories/' . $id . '/toggle', [], $this->maya());

        $this->assertSame(0, (int) $this->category('Hardware')['active']);
        $this->assertSame($hardware, $this->db->table('tickets')->where('category', 'Hardware')->countAllResults());
        $this->assertNotContains('Hardware', th_categories());
        $this->assertContains('Hardware', th_categories(false), 'filters still offer it');
        $this->assertSame('category', TicketValues::resolve(['category' => 'Hardware'])[1]);
        $this->assertSame(1, $this->audits('admin.category_deactivated'));

        $this->postForm('app/admin/categories/' . $id . '/toggle', [], $this->maya());
        $this->assertSame(1, (int) $this->category('Hardware')['active']);
    }

    public function testDeactivatingTheDefaultMovesTheDefaultToTheFirstActive(): void
    {
        $this->postForm('app/admin/categories/' . (int) $this->category('Software')['id'] . '/toggle', [], $this->maya());

        $this->assertSame(th_categories()[0], TicketValues::defaultCategory());
        $this->assertSame(TicketValues::defaultCategory(), TicketValues::resolve([])[0]['category']);
    }

    public function testDeleteIsRefusedWhileTicketsUseTheCategory(): void
    {
        $id = (int) $this->category('Hardware')['id'];

        $this->postForm('app/admin/categories/' . $id . '/delete', [], $this->maya());

        $this->assertNotNull($this->category('Hardware'));
        $this->assertSame(0, $this->audits('admin.category_deleted'));
    }

    public function testUnusedCategoryCanBeDeleted(): void
    {
        $this->postForm('app/admin/categories', ['name' => 'Telephony'], $this->maya());
        $id = (int) $this->category('Telephony')['id'];

        $this->postForm('app/admin/categories/' . $id . '/delete', [], $this->maya());

        $this->assertNull($this->category('Telephony'));
        $this->assertSame(1, $this->audits('admin.category_deleted'));
    }

    public function testMoveUpSwapsWithThePreviousCategory(): void
    {
        $id = (int) $this->category('Hardware')['id'];

        $this->postForm('app/admin/categories/' . $id . '/move', ['dir' => 'up'], $this->maya());

        $this->assertSame(['Hardware', 'Network'], array_slice(th_categories(), 0, 2));
    }

    public function testCategoriesTabRenders(): void
    {
        $result = $this->withSession($this->maya())->get('app/admin/categories');
        $result->assertOK();
        $result->assertSee('Types (Incident, Service request) and statuses are fixed');
    }
}
