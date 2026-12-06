<?php

namespace App\Controllers\Admin;

use App\Libraries\Audit;
use App\Libraries\Categories;
use App\Libraries\Settings;
use App\Libraries\TicketValues;
use CodeIgniter\HTTP\IncomingRequest;

/**
 * Admin → Ticket setup → Categories: add, rename, reorder, (de)activate,
 * choose the default, and delete a category nothing uses. Admin-only through
 * the route filter (app/Config/Routes/categories.php).
 */
class CategoriesController extends AdminBaseController
{
    private const BACK = '/app/admin/categories';

    /**
     * Tab data: the categories and, per category, how many tickets, routing
     * rules and ticket templates use it.
     */
    public static function tabData(IncomingRequest $request, ?array $me): array
    {
        if (! Categories::ready()) {
            return ['catRows' => [], 'catReady' => false, 'catDefault' => '', 'catTickets' => [], 'catRoutes' => [], 'catTemplates' => []];
        }
        $db = db_connect();
        Categories::flush();

        // Counts keyed by lower-cased name: the column collation is case-insensitive.
        $count = static function (string $sql) use ($db): array {
            $out = [];

            foreach ($db->query($sql)->getResultArray() as $r) {
                $k       = mb_strtolower((string) $r['k']);
                $out[$k] = ($out[$k] ?? 0) + (int) $r['n'];
            }

            return $out;
        };

        return [
            'catRows'      => Categories::rows(),
            'catReady'     => true,
            'catDefault'   => TicketValues::defaultCategory(),
            'catTickets'   => $count('SELECT category AS k, COUNT(*) AS n FROM tickets GROUP BY category'),
            'catRoutes'    => $count("SELECT match_value AS k, COUNT(*) AS n FROM routing_rules WHERE match_type = 'Category' GROUP BY match_value"),
            'catTemplates' => $db->tableExists('ticket_templates') ? $count('SELECT category AS k, COUNT(*) AS n FROM ticket_templates GROUP BY category') : [],
        ];
    }

    private function back()
    {
        return redirect()->to(self::BACK);
    }

    private function row(int $id): ?array
    {
        return $this->db->table('ticket_categories')->where('id', $id)->get()->getRowArray() ?: null;
    }

    /**
     * Name from the form, or null after a toast.
     */
    private function postedName(): ?string
    {
        $name = Categories::cleanName((string) $this->request->getPost('name'));
        if ($name === null) {
            $this->toast(lang('Admin.msg.categories.badName', [Categories::MAX_LENGTH]), 'warn');
        }

        return $name;
    }

    /**
     * Another row already has this name (the collation ignores case and accents).
     */
    private function nameTaken(string $name, int $exceptId = 0): ?array
    {
        $b = $this->db->table('ticket_categories')->where('name', $name);
        if ($exceptId) {
            $b->where('id !=', $exceptId);
        }

        return $b->get()->getRowArray() ?: null;
    }

    private function activeCount(): int
    {
        return $this->db->table('ticket_categories')->where('active', 1)->countAllResults();
    }

    public function create()
    {
        if (! $name = $this->postedName()) {
            return $this->back();
        }
        if ($other = $this->nameTaken($name)) {
            $this->toast($other['active'] ? lang('Admin.msg.categories.exists', [$other['name']]) : lang('Admin.msg.categories.existsInactive', [$other['name']]), 'warn');

            return $this->back();
        }
        $max = (int) ($this->db->query('SELECT COALESCE(MAX(position), 0) AS m FROM ticket_categories')->getRowArray()['m'] ?? 0);
        $now = date('Y-m-d H:i:s');
        $this->db->table('ticket_categories')->insert([
            'name' => $name, 'position' => $max + 10, 'active' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        Categories::flush();
        Audit::log('admin.category_added', $name);
        $this->toast(lang('Admin.msg.categories.added', [$name]));

        return $this->back();
    }

    public function rename(int $id)
    {
        $cat = $this->row($id);
        if (! $cat) {
            $this->toast(lang('Admin.msg.categories.notFound'), 'warn');

            return $this->back();
        }
        if (! $name = $this->postedName()) {
            return $this->back();
        }
        $old = (string) $cat['name'];
        if ($name === $old) {
            $this->toast(lang('Admin.msg.categories.unchanged'), 'warn');

            return $this->back();
        }
        if ($other = $this->nameTaken($name, $id)) {
            $this->toast(lang('Admin.msg.categories.existsPickAnother', [$other['name']]), 'warn');

            return $this->back();
        }

        $now = date('Y-m-d H:i:s');
        $this->db->transStart();
        $this->db->table('ticket_categories')->where('id', $id)->update(['name' => $name, 'updated_at' => $now]);
        // `category = old` matches case-insensitively, so old spellings like "software" follow too.
        $this->db->table('tickets')->where('category', $old)->update(['category' => $name]);
        $tickets   = $this->db->affectedRows();
        $templates = 0;
        if ($this->db->tableExists('ticket_templates')) {
            $this->db->table('ticket_templates')->where('category', $old)->update(['category' => $name]);
            $templates = $this->db->affectedRows();
        }
        $this->db->table('routing_rules')->where('match_type', 'Category')->where('match_value', $old)->update(['match_value' => $name]);
        $routes = $this->db->affectedRows();

        // Automation conditions are JSON [{field, op, value}]: equals/not_equals
        // on the old name are rewritten; pattern ones that now match
        // differently are listed for the admin to check.
        $autoUpdated = [];
        $autoReview  = [];

        foreach ($this->db->table('automations')->select('id, name, conditions')->like('conditions', 'category')->get()->getResultArray() as $a) {
            [$json, $review] = Categories::renameInConditions((string) $a['conditions'], $old, $name);
            if ($json !== null) {
                $this->db->table('automations')->where('id', $a['id'])->update(['conditions' => $json]);
                $autoUpdated[] = $a['name'];
            }
            if ($review) {
                $autoReview[] = $a['name'];
            }
        }
        if (mb_strtolower(Settings::get(TicketValues::DEFAULT_CATEGORY_KEY, TicketValues::DEFAULTS['category'])) === mb_strtolower($old)) {
            Settings::set(TicketValues::DEFAULT_CATEGORY_KEY, $name);
        }
        $this->db->transComplete();
        Categories::flush();

        if (! $this->db->transStatus()) {
            $this->toast(lang('Admin.msg.categories.renameFailed'), 'bad');

            return $this->back();
        }

        $parts = [$tickets . ' ticket' . ($tickets === 1 ? '' : 's')];
        if ($templates) {
            $parts[] = $templates . ' template' . ($templates === 1 ? '' : 's');
        }
        $parts[] = $routes . ' routing rule' . ($routes === 1 ? '' : 's');
        if ($autoUpdated) {
            $parts[] = count($autoUpdated) . ' automation' . (count($autoUpdated) === 1 ? '' : 's');
        }
        Audit::log('admin.category_renamed', '"' . $old . '" → "' . $name . '" (' . implode(', ', $parts) . ')'
            . ($autoReview ? '; check automations: ' . implode(', ', $autoReview) : ''));
        // The toast counts the same things as the audit line, in the reader's language.
        $shown = [lang('Admin.msg.categories.countTickets', [$tickets])];
        if ($templates) {
            $shown[] = lang('Admin.msg.categories.countTemplates', [$templates]);
        }
        $shown[] = lang('Admin.msg.categories.countRoutes', [$routes]);
        if ($autoUpdated) {
            $shown[] = lang('Admin.msg.categories.countAutomations', [count($autoUpdated)]);
        }
        $args = ['old' => $old, 'new' => $name, 'list' => implode(', ', $shown), 'review' => implode(', ', $autoReview)];
        $msg  = $autoReview ? lang('Admin.msg.categories.renamedReview', $args) : lang('Admin.msg.categories.renamed', $args);
        $this->toast($msg, $autoReview ? 'warn' : 'ok');

        return $this->back();
    }

    public function move(int $id)
    {
        $dir = (string) $this->request->getPost('dir');
        if (! in_array($dir, ['up', 'down'], true) || ! $this->row($id)) {
            return $this->back();
        }
        $rows  = $this->db->table('ticket_categories')->select('id, name, position')->orderBy('position')->orderBy('id')->get()->getResultArray();
        $ids   = array_map(static fn ($r) => (int) $r['id'], $rows);
        $order = Categories::moved($ids, $id, $dir);
        if ($order === $ids) {
            return $this->back();
        }
        $byId = array_column($rows, null, 'id');
        $this->db->transStart();

        foreach ($order as $i => $rid) {
            $pos = ($i + 1) * 10;
            if ((int) $byId[$rid]['position'] !== $pos) {
                $this->db->table('ticket_categories')->where('id', $rid)->update(['position' => $pos]);
            }
        }
        $this->db->transComplete();
        Categories::flush();
        Audit::log('admin.category_moved', $byId[$id]['name'] . ' ' . $dir . ' (now #' . (array_search($id, $order, true) + 1) . ')');

        return $this->back();
    }

    public function toggle(int $id)
    {
        $cat = $this->row($id);
        if (! $cat) {
            $this->toast(lang('Admin.msg.categories.notFound'), 'warn');

            return $this->back();
        }
        $on = ! (bool) $cat['active'];
        if (! $on && $this->activeCount() <= 1) {
            $this->toast(lang('Admin.msg.categories.lastActive'), 'warn');

            return $this->back();
        }
        $wasDefault = $cat['name'] === TicketValues::defaultCategory();
        $this->db->table('ticket_categories')->where('id', $id)->update(['active' => $on ? 1 : 0, 'updated_at' => date('Y-m-d H:i:s')]);
        Categories::flush();
        Audit::log($on ? 'admin.category_activated' : 'admin.category_deactivated', $cat['name']);
        $msg = match (true) {
            $on         => lang('Admin.msg.categories.activeAgain', [$cat['name']]),
            $wasDefault => lang('Admin.msg.categories.deactivatedDefault', [$cat['name'], TicketValues::defaultCategory()]),
            default     => lang('Admin.msg.categories.deactivated', [$cat['name']]),
        };
        $this->toast($msg);

        return $this->back();
    }

    public function makeDefault(int $id)
    {
        $cat = $this->row($id);
        if (! $cat || ! $cat['active']) {
            $this->toast(lang('Admin.msg.categories.defaultActiveOnly'), 'warn');

            return $this->back();
        }
        Settings::set(TicketValues::DEFAULT_CATEGORY_KEY, (string) $cat['name']);
        Audit::log('admin.category_default', $cat['name']);
        $this->toast(lang('Admin.msg.categories.madeDefault', [$cat['name']]));

        return $this->back();
    }

    public function delete(int $id)
    {
        $cat = $this->row($id);
        if (! $cat) {
            $this->toast(lang('Admin.msg.categories.notFound'), 'warn');

            return $this->back();
        }
        $name    = (string) $cat['name'];
        $tickets = $this->db->table('tickets')->where('category', $name)->countAllResults();
        $routes  = $this->db->table('routing_rules')->where('match_type', 'Category')->where('match_value', $name)->countAllResults();
        $tpls    = $this->db->tableExists('ticket_templates') ? $this->db->table('ticket_templates')->where('category', $name)->countAllResults() : 0;
        $uses    = array_filter([
            $tickets ? lang('Admin.msg.categories.countTickets', [$tickets]) : '',
            $routes ? lang('Admin.msg.categories.countRoutes', [$routes]) : '',
            $tpls ? lang('Admin.msg.categories.countTemplates', [$tpls]) : '',
        ]);
        if ($uses) {
            $this->toast(lang('Admin.msg.categories.inUse', [$name, implode(', ', $uses)]), 'warn');

            return $this->back();
        }
        if ($cat['active'] && $this->activeCount() <= 1) {
            $this->toast(lang('Admin.msg.categories.lastActive'), 'warn');

            return $this->back();
        }
        $this->db->table('ticket_categories')->where('id', $id)->delete();
        Categories::flush();
        Audit::log('admin.category_deleted', $name);
        $this->toast(lang('Admin.msg.categories.deleted', [$name]), 'bad');

        return $this->back();
    }
}
