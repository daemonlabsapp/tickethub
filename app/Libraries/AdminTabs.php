<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Controllers\Admin\AddressController;
use App\Controllers\Admin\AgentsController;
use App\Controllers\Admin\AuditController;
use App\Controllers\Admin\BrandingController;
use App\Controllers\Admin\CannedController;
use App\Controllers\Admin\CategoriesController;
use App\Controllers\Admin\DataController;
use App\Controllers\Admin\GroupsController;
use App\Controllers\Admin\IdentityController;
use App\Controllers\Admin\ImportController;
use App\Controllers\Admin\IntegrationsController;
use App\Controllers\Admin\OrgsController;
use App\Controllers\Admin\RulesController;
use App\Controllers\Admin\TemplatesController;
use App\Controllers\Admin\WebhooksController;
use CodeIgniter\HTTP\IncomingRequest;

/**
 * The Admin page's tabs: where each sits in the side nav, its label and icon,
 * which view draws its body and which class loads its data.
 *
 * A tab is served at /app/admin/<id> by AdminController::index. Its data
 * provider is a static tabData(IncomingRequest $request, ?array $me): array on
 * the tab's controller; what it returns is added to the shared admin view data
 * (and wins on a name clash). A tab with a `view` is drawn by that partial;
 * the others are drawn inline by agent/admin.php.
 *
 * To add a tab: list it here, write its body view in app/Views/agent/admin/,
 * and put its actions (and tabData(), if it needs data) in a controller under
 * app/Controllers/Admin/.
 */
final class AdminTabs
{
    /**
     * Shown for /app/admin and for an unknown tab id.
     */
    public const DEFAULT = 'agents';

    /**
     * Side-nav sections (heading key under Admin.nav.*), each with its tabs in order.
     * A tab: label (language key), icon (th_icon name), view (partial, or null
     * when agent/admin.php draws it), data (class with tabData(), or null), and
     * fullEncAlert (true for the landing tab and the tabs that store secrets:
     * they show the full encryption warning, the others a one-line version).
     *
     * @var array<string, array<string, array{label: string, icon: string, view: ?string, data: ?class-string, fullEncAlert?: bool}>>
     */
    private const SECTIONS = [
        'people' => [
            'agents' => ['label' => 'Admin.tab.agents', 'icon' => 'users', 'view' => null, 'data' => AgentsController::class, 'fullEncAlert' => true],
            'people' => ['label' => 'Admin.tab.people', 'icon' => 'user', 'view' => null, 'data' => null],
            'import' => ['label' => 'Admin.import.label', 'icon' => 'clip', 'view' => 'agent/admin/import', 'data' => ImportController::class],
            'orgs'   => ['label' => 'Admin.orgs.label', 'icon' => 'home', 'view' => 'agent/admin/orgs', 'data' => OrgsController::class],
            'groups' => ['label' => 'Admin.tab.groups', 'icon' => 'layers', 'view' => null, 'data' => GroupsController::class],
        ],
        'service' => [
            'routing' => ['label' => 'Admin.tab.routing', 'icon' => 'branch', 'view' => null, 'data' => null],
            'sla'     => ['label' => 'Admin.tab.sla', 'icon' => 'clock', 'view' => null, 'data' => null],
            'hours'   => ['label' => 'Admin.tab.hours', 'icon' => 'clock', 'view' => null, 'data' => null],
            'rules'   => ['label' => 'Admin.tab.rules', 'icon' => 'zap', 'view' => null, 'data' => RulesController::class],
        ],
        'setup' => [
            'categories' => ['label' => 'Admin.categories.label', 'icon' => 'tag', 'view' => 'agent/admin/categories', 'data' => CategoriesController::class],
            'templates'  => ['label' => 'Admin.templates.label', 'icon' => 'layers', 'view' => 'agent/admin/templates', 'data' => TemplatesController::class],
            'fields'     => ['label' => 'Admin.tab.fields', 'icon' => 'note', 'view' => null, 'data' => null],
            'canned'     => ['label' => 'Admin.canned.label', 'icon' => 'note', 'view' => 'agent/admin/canned', 'data' => CannedController::class],
        ],
        'email' => [
            'email' => ['label' => 'Admin.tab.email', 'icon' => 'mail', 'view' => null, 'data' => null],
            'mail'  => ['label' => 'Admin.tab.mail', 'icon' => 'send', 'view' => null, 'data' => null, 'fullEncAlert' => true],
        ],
        'platform' => [
            'branding'     => ['label' => 'Admin.branding.label', 'icon' => 'star', 'view' => 'agent/admin/branding', 'data' => BrandingController::class],
            'address'      => ['label' => 'Admin.address.label', 'icon' => 'lock', 'view' => 'agent/admin/address', 'data' => AddressController::class],
            'sso'          => ['label' => 'Admin.tab.sso', 'icon' => 'shield', 'view' => null, 'data' => null, 'fullEncAlert' => true],
            'identity'     => ['label' => 'Admin.identity.label', 'icon' => 'lock', 'view' => 'agent/admin/identity', 'data' => IdentityController::class, 'fullEncAlert' => true],
            'integrations' => ['label' => 'Admin.tab.integrations', 'icon' => 'link', 'view' => null, 'data' => IntegrationsController::class, 'fullEncAlert' => true],
            'webhooks'     => ['label' => 'Admin.webhooks.label', 'icon' => 'send', 'view' => 'agent/admin/webhooks', 'data' => WebhooksController::class, 'fullEncAlert' => true],
            'audit'        => ['label' => 'Admin.tab.audit', 'icon' => 'book', 'view' => null, 'data' => AuditController::class],
            'data'         => ['label' => 'Admin.data.label', 'icon' => 'trash', 'view' => 'agent/admin/data', 'data' => DataController::class],
        ],
    ];

    /**
     * The tab's definition, or null for an unknown id.
     *
     * @return array{label: string, icon: string, view: ?string, data: ?class-string, fullEncAlert?: bool}|null
     */
    public static function find(string $id): ?array
    {
        foreach (self::SECTIONS as $tabs) {
            if (isset($tabs[$id])) {
                return $tabs[$id];
            }
        }

        return null;
    }

    /**
     * The id as given when it names a tab, otherwise the default tab.
     */
    public static function resolve(string $id): string
    {
        return self::find($id) !== null ? $id : self::DEFAULT;
    }

    /**
     * The side nav: translated section heading => [[id, translated label, icon], …].
     *
     * @return array<string, list<array{string, string, string}>>
     */
    public static function nav(): array
    {
        $nav = [];

        foreach (self::SECTIONS as $section => $tabs) {
            foreach ($tabs as $id => $tab) {
                $nav[lang('Admin.nav.' . $section)][] = [$id, lang($tab['label']), $tab['icon']];
            }
        }

        return $nav;
    }

    /**
     * The tab's own view data (empty when it has no provider).
     */
    public static function data(string $id, IncomingRequest $request, ?array $me): array
    {
        $provider = self::find($id)['data'] ?? null;

        return $provider !== null ? (array) $provider::tabData($request, $me) : [];
    }
}
