<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Commands\Retention;
use App\Enums\TicketStatus;
use App\Libraries\Audit;
use App\Libraries\Settings;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;
use Throwable;

/**
 * Admin → Data retention: saves the retention settings the cron command reads.
 */
class DataController extends AdminBaseController
{
    /**
     * Tab data: the retention settings, what the next run would remove, and table totals.
     */
    public static function tabData(IncomingRequest $request, ?array $me): array
    {
        try {
            $plan = Retention::plan();
        } catch (Throwable $e) {
            // Deliberately broad: a preview that cannot be worked out (database or disk) is shown as such, not as a broken page.
            $plan = ['error' => $e->getMessage()];
        }
        $db = db_connect();

        return [
            'retentionPlan'     => $plan,
            'retentionSettings' => Retention::settings(),
            'retentionTotals'   => [
                'closed'  => (int) $db->table('tickets')->where('status', TicketStatus::Closed->value)->countAllResults(),
                'audit'   => (int) $db->table('audit_log')->countAllResults(),
                'webhook' => (int) $db->table('webhook_deliveries')->countAllResults(),
                'notif'   => (int) $db->table('notifications')->where('read_at IS NOT NULL', null, false)->countAllResults(),
            ],
        ];
    }

    public function save(): RedirectResponse
    {
        $p    = $this->request->getPost();
        $days = static fn ($v) => (string) max(0, min(3650, (int) $v));
        Settings::saveMany([
            'retention_closed_days'           => $days($p['retention_closed_days'] ?? 0),
            'retention_purge_attachments'     => isset($p['retention_purge_attachments']) ? '1' : '0',
            'retention_audit_days'            => $days($p['retention_audit_days'] ?? 0),
            'retention_webhook_delivery_days' => $days($p['retention_webhook_delivery_days'] ?? 0),
            'retention_notification_days'     => $days($p['retention_notification_days'] ?? 0),
            'retention_log_days'              => $days($p['retention_log_days'] ?? Retention::LOG_DAYS_DEFAULT),
        ]);
        $s = Retention::settings();
        Audit::log('admin.retention_saved', 'closed=' . $s['closed_days'] . 'd attachments=' . ($s['purge_attachments'] ? 1 : 0)
            . ' audit=' . $s['audit_days'] . 'd webhooks=' . $s['webhook_days'] . 'd notifications=' . $s['notification_days'] . 'd logs=' . $s['log_days'] . 'd');
        $this->toast(lang('Admin.msg.data.saved'));

        return redirect()->to('/app/admin/data');
    }
}
