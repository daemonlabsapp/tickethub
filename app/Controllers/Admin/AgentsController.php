<?php

namespace App\Controllers\Admin;

use App\Libraries\Audit;
use App\Libraries\Groups;
use CodeIgniter\HTTP\IncomingRequest;

/**
 * Admin → Agents & roles: invite and edit staff accounts. Switching an
 * account on or off is ToggleController.
 */
class AgentsController extends AdminBaseController
{
    /**
     * Tab data: open tickets per agent, as one GROUP BY rather than loading every open ticket.
     */
    public static function tabData(IncomingRequest $request, ?array $me): array
    {
        $openByAgent = [];

        foreach (db_connect()->table('tickets')->select('agent_id, COUNT(*) AS n')->whereIn('status', TH_OPEN_STATES)
            ->where('agent_id IS NOT NULL', null, false)->groupBy('agent_id')->get()->getResultArray() as $r) {
            $openByAgent[(int) $r['agent_id']] = (int) $r['n'];
        }

        return ['openByAgent' => $openByAgent];
    }

    public function create()
    {
        $p = $this->request->getPost();
        if (! $this->newUserAcceptable($p)) {
            return redirect()->back();
        }
        $now  = date('Y-m-d H:i:s');
        $temp = $this->randomPassword();
        $this->db->table('users')->insert([
            'name'          => $p['name'], 'email' => strtolower(trim($p['email'])),
            'password_hash' => password_hash($temp, PASSWORD_DEFAULT),
            'role'          => in_array($p['role'] ?? '', ['Agent', 'Supervisor', 'Administrator'], true) ? $p['role'] : 'Agent',
            'title'         => ($p['title'] ?? '') ?: 'Support Analyst', 'group_id' => Groups::existing((int) ($p['group_id'] ?? 0)) ?? Groups::defaultId(),
            'color'         => 'violet', 'active' => 1, 'must_change_password' => 1,
            'created_at'    => $now, 'updated_at' => $now,
        ]);
        Audit::log('admin.agent_invited', $p['email']);
        $this->toast($this->inviteMessage($p['name'], $p['email'], $temp));

        return redirect()->to('/app/admin/agents');
    }

    public function update(int $id)
    {
        $u = $this->db->table('users')->where('id', $id)->whereIn('role', ['Administrator', 'Supervisor', 'Agent'])->get()->getRowArray();
        $p = $this->request->getPost();
        if (! $u || empty($p['name'])) {
            $this->toast(lang('Admin.msg.agents.notFound'), 'warn');

            return redirect()->to('/app/admin/agents');
        }
        if ((int) $u['id'] === (int) $this->me['id'] && ($p['role'] ?? '') !== 'Administrator') {
            $this->toast(lang('Admin.msg.agents.noSelfDemote'), 'warn');

            return redirect()->to('/app/admin/agents');
        }
        $this->db->table('users')->where('id', $id)->update([
            'name'       => $p['name'], 'title' => ($p['title'] ?? '') ?: $u['title'],
            'role'       => in_array($p['role'] ?? '', ['Agent', 'Supervisor', 'Administrator'], true) ? $p['role'] : $u['role'],
            'group_id'   => Groups::existing((int) ($p['group_id'] ?? 0)) ?? $u['group_id'],
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        Audit::log('admin.agent_updated', $u['email'] . ' → role ' . ($p['role'] ?? $u['role']));
        $this->toast(lang('Admin.msg.users.updated', [$p['name']]));

        return redirect()->to('/app/admin/agents');
    }
}
