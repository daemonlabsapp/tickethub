<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Libraries\Audit;
use App\Libraries\Users;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * The on/off switch shown on several Admin tabs: agents and people, SLA
 * policies, automations, email templates and routing rules.
 */
class ToggleController extends AdminBaseController
{
    public function toggle(string $kind, int $id): RedirectResponse
    {
        [$table, $label] = match ($kind) {
            'agent'    => ['users', 'name'],
            'sla'      => ['slas', 'name'],
            'rule'     => ['automations', 'name'],
            'template' => ['email_templates', 'name'],
            'route'    => ['routing_rules', 'match_value'],
            default    => [null, null],
        };
        if ($table) {
            $row = $this->db->table($table)->where('id', $id)->get()->getRowArray();
            if ($row) {
                if ($table === 'users' && (int) $row['id'] === (int) $this->me['id']) {
                    $this->toast(lang('Admin.msg.toggle.noSelf'), 'warn');

                    return redirect()->back();
                }
                $on = ! (int) $row['active'];
                $this->db->table($table)->where('id', $id)->update(['active' => (int) $on]);
                if ($table === 'users' && ! $on) {
                    // Reactivating later must not bring the old sessions or remembered devices back.
                    Users::signOutEverywhere($id);
                }
                Audit::log('admin.toggle', $kind . ' "' . $row[$label] . '" → ' . ($on ? 'on' : 'off'));
                $this->toast(match ($kind) {
                    'agent'    => $on ? lang('Admin.msg.toggle.on.agent', [$row[$label]]) : lang('Admin.msg.toggle.off.agent', [$row[$label]]),
                    'sla'      => $on ? lang('Admin.msg.toggle.on.sla', [$row[$label]]) : lang('Admin.msg.toggle.off.sla', [$row[$label]]),
                    'rule'     => $on ? lang('Admin.msg.toggle.on.rule', [$row[$label]]) : lang('Admin.msg.toggle.off.rule', [$row[$label]]),
                    'template' => $on ? lang('Admin.msg.toggle.on.template', [$row[$label]]) : lang('Admin.msg.toggle.off.template', [$row[$label]]),
                    default    => $on ? lang('Admin.msg.toggle.on.route', [$row[$label]]) : lang('Admin.msg.toggle.off.route', [$row[$label]]),
                }, $on ? 'ok' : 'warn');
            }
        }

        return redirect()->back();
    }
}
