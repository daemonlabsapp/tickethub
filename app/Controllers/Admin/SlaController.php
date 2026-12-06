<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Libraries\Audit;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * Admin → SLA policies.
 */
class SlaController extends AdminBaseController
{
    /**
     * The policy's priority (see App\Libraries\SlaPolicy), or none: matched by name.
     */
    private function priority(array $p): array
    {
        $priority = (string) ($p['priority'] ?? '');

        return ['priority' => array_key_exists($priority, TH_PRIORITY) ? $priority : null];
    }

    public function create(): RedirectResponse
    {
        $p = $this->request->getPost();
        if (empty($p['name'])) {
            $this->toast(lang('Admin.msg.sla.nameRequired'), 'warn');

            return redirect()->back();
        }
        $this->db->table('slas')->insert([
            'name'       => $p['name'], 'first_response' => ($p['first_response'] ?? '') ?: '1 hour',
            'resolution' => ($p['resolution'] ?? '') ?: '8 hours',
            'hours'      => $p['hours'] ?? 'Business hours', 'escalation' => ($p['escalation'] ?? '') ?: 'None', 'active' => 1,
        ] + $this->priority($p));
        Audit::log('admin.sla_added', $p['name']);
        $this->toast(lang('Admin.msg.sla.created'));

        return redirect()->to('/app/admin/sla');
    }

    public function update(int $id): RedirectResponse
    {
        $p = $this->request->getPost();
        if (empty($p['name'])) {
            $this->toast(lang('Admin.msg.sla.nameRequired'), 'warn');
        } else {
            $this->db->table('slas')->where('id', $id)->update([
                'name'       => $p['name'], 'first_response' => ($p['first_response'] ?? '') ?: '1 hour',
                'resolution' => ($p['resolution'] ?? '') ?: '8 hours', 'hours' => $p['hours'] ?? 'Business hours',
                'escalation' => ($p['escalation'] ?? '') ?: 'None',
            ] + $this->priority($p));
            Audit::log('admin.sla_updated', $p['name']);
            $this->toast(lang('Admin.msg.sla.updated'));
        }

        return redirect()->to('/app/admin/sla');
    }

    public function delete(int $id): RedirectResponse
    {
        $s = $this->db->table('slas')->where('id', $id)->get()->getRowArray();
        $this->db->table('slas')->where('id', $id)->delete();
        Audit::log('admin.sla_deleted', $s['name'] ?? (string) $id);
        $this->toast(lang('Admin.msg.sla.deleted'), 'bad');

        return redirect()->to('/app/admin/sla');
    }
}
