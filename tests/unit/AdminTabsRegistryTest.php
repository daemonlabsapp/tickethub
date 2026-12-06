<?php

declare(strict_types=1);

use App\Libraries\AdminTabs;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The Admin tab registry: every tab it lists can be drawn and loaded, ids are
 * unique, and the side nav keeps its sections and order.
 *
 * @internal
 */
final class AdminTabsRegistryTest extends CIUnitTestCase
{
    /**
     * @return list<string>
     */
    private function ids(): array
    {
        $ids = [];

        foreach (AdminTabs::nav() as $items) {
            foreach ($items as [$id]) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public function testTheSideNavKeepsItsSectionsAndOrder(): void
    {
        $this->assertSame([
            'agents', 'people', 'import', 'orgs', 'groups',
            'routing', 'sla', 'hours', 'rules',
            'categories', 'templates', 'fields', 'canned',
            'email', 'mail',
            'branding', 'address', 'sso', 'identity', 'integrations', 'webhooks', 'audit', 'data',
        ], $this->ids());
        $this->assertCount(5, AdminTabs::nav());
    }

    public function testEveryTabCanBeDrawnAndLoaded(): void
    {
        foreach ($this->ids() as $id) {
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_-]*$/', $id);
            $tab = AdminTabs::find($id);
            $this->assertNotNull($tab);
            if ($tab['view'] !== null) {
                $this->assertFileExists(APPPATH . 'Views/' . $tab['view'] . '.php', "tab {$id}");
            }
            if ($tab['data'] !== null) {
                $this->assertTrue(method_exists($tab['data'], 'tabData'), "{$tab['data']}::tabData() for tab {$id}");
            }
        }
    }

    public function testAnUnknownIdFallsBackToTheDefaultTab(): void
    {
        $this->assertSame('mail', AdminTabs::resolve('mail'));
        $this->assertSame(AdminTabs::DEFAULT, AdminTabs::resolve('no-such-tab'));
        $this->assertNull(AdminTabs::find('no-such-tab'));
    }
}
