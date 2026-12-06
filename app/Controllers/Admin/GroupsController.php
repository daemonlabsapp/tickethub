<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Libraries\Audit;
use App\Libraries\Settings;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * Admin → Groups: the queues tickets are routed to.
 */
class GroupsController extends AdminBaseController
{
    /**
     * Tab data: open tickets per group, as one GROUP BY rather than loading every open ticket.
     */
    public static function tabData(IncomingRequest $request, ?array $me): array
    {
        $openByGroup = [];

        foreach (db_connect()->table('tickets')->select('group_id, COUNT(*) AS n')->whereIn('status', TH_OPEN_STATES)
            ->groupBy('group_id')->get()->getResultArray() as $r) {
            $openByGroup[(int) $r['group_id']] = (int) $r['n'];
        }

        return ['openByGroup' => $openByGroup];
    }

    public function create(): RedirectResponse
    {
        $p = $this->request->getPost();
        if (empty($p['name'])) {
            $this->toast(lang('Admin.msg.groups.nameRequired'), 'warn');

            return redirect()->back();
        }
        $this->db->table('groups')->insert([
            'name'     => $p['name'], 'description' => ($p['description'] ?? '') ?: '—',
            'hours_id' => (int) ($p['hours_id'] ?? 1),
        ]);
        Audit::log('admin.group_added', $p['name']);
        $this->toast(lang('Admin.msg.groups.created'));

        return redirect()->to('/app/admin/groups');
    }

    public function update(int $id): RedirectResponse
    {
        $p = $this->request->getPost();
        if (empty($p['name'])) {
            $this->toast(lang('Admin.msg.groups.nameRequired'), 'warn');
        } else {
            $this->db->table('groups')->where('id', $id)->update([
                'name' => $p['name'], 'description' => ($p['description'] ?? '') ?: '—', 'hours_id' => (int) ($p['hours_id'] ?? 1),
            ]);
            Audit::log('admin.group_updated', $p['name']);
            $this->toast(lang('Admin.msg.groups.updated'));
        }

        return redirect()->to('/app/admin/groups');
    }

    public function delete(int $id): RedirectResponse
    {
        $uses = $this->groupUses($id);
        if ($uses) {
            $this->toast(lang('Admin.msg.groups.inUse', [implode(', ', $uses)]), 'warn');
        } else {
            $g = $this->db->table('groups')->where('id', $id)->get()->getRowArray();
            $this->db->table('groups')->where('id', $id)->delete();
            Audit::log('admin.group_deleted', $g['name'] ?? (string) $id);
            $this->toast(lang('Admin.msg.groups.deleted'), 'bad');
        }

        return redirect()->to('/app/admin/groups');
    }

    /**
     * Everything that still points at a group, as translated phrases ("3
     * tickets", "1 routing rule"…); empty when it can go. A group in use is
     * refused rather than reassigned: where its tickets, people and rules
     * should go instead is a decision for the admin, not a guess. The
     * foreign keys refuse it too; this says why.
     *
     * @return list<string>
     */
    private function groupUses(int $id): array
    {
        $count  = fn (string $table): int => $this->db->table($table)->where('group_id', $id)->countAllResults();
        $counts = [
            'tickets'   => $count('tickets'),
            'people'    => $count('users'),
            'routing'   => $count('routing_rules'),
            'catalog'   => $count('catalog_items'),
            'canned'    => $count('canned_responses'),
            'templates' => $count('ticket_templates'),
        ];

        // Rules that move tickets into the group (the action value is its id).
        $counts['automations'] = 0;

        foreach ($this->db->table('automations')->select('actions')->get()->getResultArray() as $rule) {
            foreach (json_decode((string) ($rule['actions'] ?? ''), true) ?: [] as $action) {
                if (($action['type'] ?? '') === 'move_group' && (int) ($action['value'] ?? 0) === $id) {
                    $counts['automations']++;
                    break;
                }
            }
        }

        $uses = [];

        foreach ($counts as $key => $n) {
            if ($n > 0) {
                $uses[] = lang('Admin.msg.groups.uses.' . $key, [$n]);
            }
        }
        if ((int) Settings::get('default_group_id', '0') === $id) {
            $uses[] = lang('Admin.msg.groups.uses.default');
        }

        return $uses;
    }
}
