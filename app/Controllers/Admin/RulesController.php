<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Libraries\Audit;
use App\Libraries\AutomationEngine;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * Admin → Automations: condition/action rules run by AutomationEngine, a
 * "run now" button and the execution log shown under the rules.
 */
class RulesController extends AdminBaseController
{
    /**
     * Tab data: the filtered, sorted, paginated automation log.
     */
    public static function tabData(IncomingRequest $request, ?array $me): array
    {
        $db      = db_connect();
        $filters = [
            'log_kind' => in_array($request->getGet('log_kind'), ['routing', 'automation'], true) ? $request->getGet('log_kind') : '',
            'log_q'    => trim((string) $request->getGet('log_q')),
            'log_sort' => $request->getGet('log_sort') === 'asc' ? 'asc' : 'desc',
        ];

        $b = $db->table('automation_log');
        if ($filters['log_kind'] !== '') {
            $b->where('kind', $filters['log_kind']);
        }
        if ($filters['log_q'] !== '') {
            $b->groupStart()
                ->like('ticket_code', th_like($filters['log_q']))
                ->orLike('rule_name', th_like($filters['log_q']))
                ->orLike('summary', th_like($filters['log_q']))
                ->groupEnd();
        }
        $total = $b->countAllResults(false);

        $perPage = 20;
        $page    = max(1, min((int) ($request->getGet('page') ?: 1), max(1, (int) ceil($total / $perPage))));
        $rows    = $b->orderBy('id', $filters['log_sort'] === 'asc' ? 'ASC' : 'DESC')
            ->limit($perPage, ($page - 1) * $perPage)->get()->getResultArray();

        return ['autoLog' => $rows, 'logTotal' => $total, 'logPage' => $page, 'logPerPage' => $perPage, 'logFilters' => $filters];
    }

    /**
     * Parse the builder's parallel arrays into validated conditions/actions JSON.
     */
    private function payload(): ?array
    {
        $p = $this->request->getPost();
        if (empty($p['name'])) {
            $this->toast(lang('Admin.msg.rules.nameRequired'), 'warn');

            return null;
        }

        $conditions = [];

        foreach ((array) ($p['cond_field'] ?? []) as $i => $field) {
            $op    = (string) ($p['cond_op'][$i] ?? '');
            $value = trim((string) ($p['cond_value'][$i] ?? ''));
            if (! in_array($field, AutomationEngine::CONDITION_FIELDS, true) || ! in_array($op, AutomationEngine::OPERATORS, true)) {
                continue;
            }
            if ($value === '' && ! in_array($op, ['not_contains', 'not_equals'], true)) {
                continue;
            }
            $conditions[] = ['field' => $field, 'op' => $op, 'value' => $value];
        }

        $actions = [];

        foreach ((array) ($p['act_type'] ?? []) as $i => $type) {
            $value = trim((string) ($p['act_value'][$i] ?? ''));
            if (! in_array($type, AutomationEngine::ACTION_TYPES, true)) {
                continue;
            }
            if ($value === '' && $type !== 'escalate') {
                continue;
            }
            $actions[] = ['type' => $type, 'value' => $value];
        }
        if (! $actions) {
            $this->toast(lang('Admin.msg.rules.needAction'), 'warn');

            return null;
        }

        return [
            'name'       => $p['name'],
            'when_event' => in_array($p['when_event'] ?? '', ['Ticket is created', 'Ticket is updated', 'Time is reached'], true) ? $p['when_event'] : 'Ticket is created',
            'conditions' => json_encode($conditions),
            'actions'    => json_encode($actions),
        ];
    }

    public function create(): RedirectResponse
    {
        if ($data = $this->payload()) {
            $data += ['runs' => 0, 'active' => 1];
            $this->db->table('automations')->insert($data);
            Audit::log('admin.rule_added', $data['name']);
            $this->toast(lang('Admin.msg.rules.created'));
        }

        return redirect()->to('/app/admin/rules');
    }

    public function update(int $id): RedirectResponse
    {
        if ($data = $this->payload()) {
            $this->db->table('automations')->where('id', $id)->update($data);
            // Edited rules may fire again on tickets they already touched.
            $this->db->table('automation_runs')->where('rule_id', $id)->delete();
            Audit::log('admin.rule_updated', $data['name']);
            $this->toast(lang('Admin.msg.rules.updated'));
        }

        return redirect()->to('/app/admin/rules');
    }

    public function delete(int $id): RedirectResponse
    {
        $r = $this->db->table('automations')->where('id', $id)->get()->getRowArray();
        $this->db->table('automations')->where('id', $id)->delete();
        Audit::log('admin.rule_deleted', $r['name'] ?? (string) $id);
        $this->toast(lang('Admin.msg.rules.deleted'), 'bad');

        return redirect()->to('/app/admin/rules');
    }

    public function run(): RedirectResponse
    {
        $actions = (new AutomationEngine())->run();
        Audit::log('admin.rules_run', count($actions) . ' action(s)');
        $this->toast($actions
            ? lang('Admin.msg.rules.ran', ['n' => count($actions), 'list' => implode(' · ', array_slice($actions, 0, 3)) . (count($actions) > 3 ? ' …' : '')])
            : lang('Admin.msg.rules.nothingToDo'));

        return redirect()->to('/app/admin/rules');
    }
}
