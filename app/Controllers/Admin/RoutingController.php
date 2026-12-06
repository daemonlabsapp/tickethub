<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Libraries\Audit;
use App\Libraries\Settings;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * Admin → Routing: ordered rules that send new tickets to a group (and
 * optionally an agent and priority), the fallback group and auto-assignment.
 */
class RoutingController extends AdminBaseController
{
    private function payload(): ?array
    {
        $p = $this->request->getPost();
        if (trim((string) ($p['match_value'] ?? '')) === '' || empty($p['group_id'])) {
            $this->toast(lang('Admin.msg.routing.needed'), 'warn');

            return null;
        }

        return [
            'position'    => (int) ($p['position'] ?? 10),
            'match_type'  => in_array($p['match_type'] ?? '', ['Category', 'Subject contains', 'Source'], true) ? $p['match_type'] : 'Category',
            'match_value' => trim((string) $p['match_value']),
            'group_id'    => (int) $p['group_id'],
            'agent_id'    => ! empty($p['agent_id']) ? (int) $p['agent_id'] : null,
            'priority'    => in_array($p['priority'] ?? '', ['Urgent', 'High', 'Medium', 'Low'], true) ? $p['priority'] : null,
        ];
    }

    public function create(): RedirectResponse
    {
        if ($data = $this->payload()) {
            $data['active'] = 1;
            $this->db->table('routing_rules')->insert($data);
            Audit::log('admin.route_added', $data['match_type'] . ' "' . $data['match_value'] . '"');
            $this->toast(lang('Admin.msg.routing.added'));
        }

        return redirect()->to('/app/admin/routing');
    }

    public function update(int $id): RedirectResponse
    {
        if ($data = $this->payload()) {
            $this->db->table('routing_rules')->where('id', $id)->update($data);
            Audit::log('admin.route_updated', $data['match_type'] . ' "' . $data['match_value'] . '"');
            $this->toast(lang('Admin.msg.routing.updated'));
        }

        return redirect()->to('/app/admin/routing');
    }

    public function delete(int $id): RedirectResponse
    {
        $this->db->table('routing_rules')->where('id', $id)->delete();
        Audit::log('admin.route_deleted', (string) $id);
        $this->toast(lang('Admin.msg.routing.deleted'), 'bad');

        return redirect()->to('/app/admin/routing');
    }

    /**
     * The fallback group for tickets no rule matches, and load-balanced auto-assignment.
     */
    public function saveDefaults(): RedirectResponse
    {
        $gid = (int) $this->request->getPost('default_group_id');
        if ($this->db->table('groups')->where('id', $gid)->countAllResults()) {
            Settings::set('default_group_id', (string) $gid);
            $this->toast(lang('Admin.msg.routing.defaultsSaved'));
        }
        // Same form, so one save covers both fallback team and balancing.
        Settings::set('auto_assign', $this->request->getPost('auto_assign') ? '1' : '0');
        Audit::log('admin.routing_defaults', 'group ' . $gid . ', auto_assign=' . ($this->request->getPost('auto_assign') ? '1' : '0'));

        return redirect()->to('/app/admin/routing');
    }
}
