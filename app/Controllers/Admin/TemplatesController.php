<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Enums\Role;
use App\Libraries\Audit;
use App\Libraries\TicketIntake;
use App\Libraries\TicketValues;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;
use DateInvalidTimeZoneException;
use DateTimeZone;

/**
 * Admin → Ticket templates: templates and the recurring schedules built on them.
 */
class TemplatesController extends AdminBaseController
{
    /**
     * Tab data: the ticket templates, their recurring schedules and the people a schedule can raise tickets for.
     */
    public static function tabData(IncomingRequest $request, ?array $me): array
    {
        $db   = db_connect();
        $rows = $db->table('ticket_templates')->orderBy('name')->get()->getResultArray();
        $rec  = $db->query(
            'SELECT r.*, t.name AS template_name, u.name AS requester_name FROM recurring_tickets r
             JOIN ticket_templates t ON t.id = r.template_id LEFT JOIN users u ON u.id = r.requester_id
             ORDER BY r.active DESC, r.next_run_at ASC',
        )->getResultArray();

        return [
            'tplRows'       => $rows, 'recurringRows' => $rec,
            'tplRequesters' => $db->table('users')->select('id, name, dept')->where('active', 1)->orderBy('name')->get()->getResultArray(),
        ];
    }

    private function back(): RedirectResponse
    {
        return redirect()->to('/app/admin/templates');
    }

    // ---------- templates ----------

    private function templatePayload(): ?array
    {
        $p       = $this->request->getPost();
        $name    = trim((string) ($p['name'] ?? ''));
        $subject = trim((string) ($p['subject'] ?? ''));
        $body    = trim((string) ($p['body'] ?? ''));
        if ($name === '' || $subject === '' || $body === '') {
            $this->toast(lang('Admin.msg.templates.needFields'), 'warn');

            return null;
        }
        $groupId = (int) ($p['group_id'] ?? 0) ?: null;
        if ($groupId && ! $this->db->table('groups')->where('id', $groupId)->countAllResults()) {
            $groupId = null;
        }
        $agentId = (int) ($p['agent_id'] ?? 0) ?: null;
        if ($agentId && ! $this->db->table('users')->where('id', $agentId)->whereIn('role', Role::STAFF)->countAllResults()) {
            $agentId = null;
        }
        $tasks = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string) ($p['tasks'] ?? '')) ?: []), static fn ($t) => $t !== ''));

        return [
            'name'       => mb_substr($name, 0, 100), 'subject' => mb_substr($subject, 0, 250), 'body' => $body,
            'type'       => in_array($p['type'] ?? '', TicketValues::allowed('type'), true) ? $p['type'] : TicketValues::DEFAULTS['type'],
            'priority'   => in_array($p['priority'] ?? '', TicketValues::allowed('priority'), true) ? $p['priority'] : TicketValues::DEFAULTS['priority'],
            'category'   => in_array($p['category'] ?? '', th_categories(), true) ? $p['category'] : TicketValues::defaultCategory(),
            'group_id'   => $groupId, 'agent_id' => $agentId,
            'tasks'      => json_encode(array_map(static fn ($t) => mb_substr($t, 0, 255), $tasks)),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
    }

    public function create(): RedirectResponse
    {
        if ($row = $this->templatePayload()) {
            $row['created_by'] = (int) $this->me['id'];
            $row['created_at'] = $row['updated_at'];
            $this->db->table('ticket_templates')->insert($row);
            Audit::log('template.created', $row['name']);
            $this->toast(lang('Admin.msg.templates.added', [$row['name']]));
        }

        return $this->back();
    }

    public function update(int $id): RedirectResponse
    {
        if (! $this->db->table('ticket_templates')->where('id', $id)->countAllResults()) {
            return $this->back();
        }
        if ($row = $this->templatePayload()) {
            $this->db->table('ticket_templates')->where('id', $id)->update($row);
            Audit::log('template.updated', $row['name']);
            $this->toast(lang('Admin.msg.templates.saved'));
        }

        return $this->back();
    }

    public function delete(int $id): RedirectResponse
    {
        $t = $this->db->table('ticket_templates')->where('id', $id)->get()->getRowArray();
        if ($t) {
            $this->db->table('recurring_tickets')->where('template_id', $id)->delete();
            $this->db->table('ticket_templates')->where('id', $id)->delete();
            Audit::log('template.deleted', $t['name']);
            $this->toast(lang('Admin.msg.templates.removed'), 'warn');
        }

        return $this->back();
    }

    // ---------- recurring ----------

    private function recurringPayload(): ?array
    {
        $p           = $this->request->getPost();
        $templateId  = (int) ($p['template_id'] ?? 0);
        $requesterId = (int) ($p['requester_id'] ?? 0);
        if (! $this->db->table('ticket_templates')->where('id', $templateId)->countAllResults()) {
            $this->toast(lang('Admin.msg.templates.pickTemplate'), 'warn');

            return null;
        }
        if (! $this->db->table('users')->where('id', $requesterId)->where('active', 1)->countAllResults()) {
            $this->toast(lang('Admin.msg.templates.pickRequester'), 'warn');

            return null;
        }
        $tz = trim((string) ($p['tz'] ?? '')) ?: 'UTC';

        try {
            new DateTimeZone($tz);
        } catch (DateInvalidTimeZoneException) {
            $this->toast(lang('Admin.msg.templates.badTz', [$tz]), 'warn');

            return null;
        }
        $at = (string) ($p['at_time'] ?? '09:00');
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $at)) {
            $at = '09:00';
        }
        $every   = in_array($p['every'] ?? '', ['day', 'week', 'month'], true) ? $p['every'] : 'week';
        $weekday = ($p['weekday'] ?? '') !== '' ? max(0, min(6, (int) $p['weekday'])) : null;
        $dom     = ($p['day_of_month'] ?? '') !== '' ? max(1, min(31, (int) $p['day_of_month'])) : null;

        $row = [
            'template_id'  => $templateId, 'requester_id' => $requesterId,
            'every'        => $every, 'interval' => max(1, min(52, (int) ($p['interval'] ?? 1))),
            'weekday'      => $every === 'week' ? $weekday : null,
            'day_of_month' => $every === 'month' ? $dom : null,
            'at_time'      => $at . ':00', 'tz' => mb_substr($tz, 0, 64),
        ];
        $row['next_run_at'] = TicketIntake::nextRun($row);

        return $row;
    }

    public function createRecurring(): RedirectResponse
    {
        if ($row = $this->recurringPayload()) {
            $row['active']     = 1;
            $row['created_at'] = date('Y-m-d H:i:s');
            $this->db->table('recurring_tickets')->insert($row);
            Audit::log('recurring.created', 'template #' . $row['template_id'] . ' every ' . $row['interval'] . ' ' . $row['every']);
            $this->toast(lang('Admin.msg.templates.scheduleAdded', [th_date($row['next_run_at'])]));
        }

        return $this->back();
    }

    public function updateRecurring(int $id): RedirectResponse
    {
        if (! $this->db->table('recurring_tickets')->where('id', $id)->countAllResults()) {
            return $this->back();
        }
        if ($row = $this->recurringPayload()) {
            $this->db->table('recurring_tickets')->where('id', $id)->update($row);
            Audit::log('recurring.updated', '#' . $id);
            $this->toast(lang('Admin.msg.templates.scheduleSaved', [th_date($row['next_run_at'])]));
        }

        return $this->back();
    }

    public function toggleRecurring(int $id): RedirectResponse
    {
        $r = $this->db->table('recurring_tickets')->where('id', $id)->get()->getRowArray();
        if ($r) {
            $on  = ! (int) $r['active'];
            $upd = ['active' => (int) $on];
            if ($on) {
                // Re-enabling after a gap must not fire every missed run at once.
                $upd['next_run_at'] = TicketIntake::nextRun($r);
            }
            $this->db->table('recurring_tickets')->where('id', $id)->update($upd);
            $this->toast($on ? lang('Admin.msg.templates.scheduleEnabled') : lang('Admin.msg.templates.schedulePaused'), $on ? 'ok' : 'warn');
        }

        return $this->back();
    }

    public function deleteRecurring(int $id): RedirectResponse
    {
        $this->db->table('recurring_tickets')->where('id', $id)->delete();
        $this->toast(lang('Admin.msg.templates.scheduleRemoved'), 'warn');

        return $this->back();
    }
}
