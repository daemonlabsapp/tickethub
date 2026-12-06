<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Enums\Role;
use App\Libraries\Audit;
use App\Libraries\Groups;
use App\Libraries\Users;
use App\Models\UserModel;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;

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

    public function create(): RedirectResponse
    {
        $p = $this->request->getPost();
        if (! $this->newUserAcceptable($p)) {
            return redirect()->back();
        }
        $temp  = $this->randomPassword();
        $model = new UserModel();
        $ok    = $model->insert(UserModel::fit([
            'name'          => $p['name'], 'email' => Users::normalize($p['email']),
            'password_hash' => password_hash($temp, PASSWORD_DEFAULT),
            'role'          => Role::isStaff($p['role'] ?? '') ? $p['role'] : Role::Agent->value,
            'title'         => ($p['title'] ?? '') ?: 'Support Analyst', 'group_id' => Groups::existing((int) ($p['group_id'] ?? 0)) ?? Groups::defaultId(),
            'color'         => 'violet', 'active' => 1, 'must_change_password' => 1,
        ]));
        if ($ok === false) {
            $this->toast($model->firstError(), 'warn');

            return redirect()->back();
        }
        Audit::log('admin.agent_invited', $p['email']);
        $this->toast($this->inviteMessage($p['name'], $p['email'], $temp));

        return redirect()->to('/app/admin/agents');
    }

    public function update(int $id): RedirectResponse
    {
        $u = $this->db->table('users')->where('id', $id)->whereIn('role', Role::STAFF)->get()->getRowArray();
        $p = $this->request->getPost();
        if (! $u || empty($p['name'])) {
            $this->toast(lang('Admin.msg.agents.notFound'), 'warn');

            return redirect()->to('/app/admin/agents');
        }
        if ((int) $u['id'] === (int) $this->me['id'] && ($p['role'] ?? '') !== Role::Administrator->value) {
            $this->toast(lang('Admin.msg.agents.noSelfDemote'), 'warn');

            return redirect()->to('/app/admin/agents');
        }
        $model = new UserModel();
        if (! $model->update($id, UserModel::fit([
            'name'     => $p['name'], 'title' => ($p['title'] ?? '') ?: $u['title'],
            'role'     => Role::isStaff($p['role'] ?? '') ? $p['role'] : $u['role'],
            'group_id' => Groups::existing((int) ($p['group_id'] ?? 0)) ?? $u['group_id'],
        ]))) {
            $this->toast($model->firstError(), 'warn');

            return redirect()->to('/app/admin/agents');
        }
        Audit::log('admin.agent_updated', $u['email'] . ' → role ' . ($p['role'] ?? $u['role']));
        $this->toast(lang('Admin.msg.users.updated', [$p['name']]));

        return redirect()->to('/app/admin/agents');
    }
}
