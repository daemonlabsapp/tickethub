<?php

declare(strict_types=1);

namespace App\Commands;

use App\Enums\TicketStatus;
use App\Libraries\Audit;
use App\Libraries\Settings;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Data retention.
 *
 *   php spark tickethub:retention [--dry-run]
 *
 * Driven by the settings under Admin → Data retention:
 *   retention_closed_days            purge Closed tickets untouched for N days (0 = keep forever)
 *   retention_purge_attachments      also delete their attachment files (0/1)
 *   retention_audit_days             purge audit_log rows older than N days (0 = keep)
 *   retention_webhook_delivery_days  purge webhook_deliveries older than N days (0 = keep)
 *   retention_notification_days      purge READ notifications older than N days (0 = keep)
 *   retention_log_days               delete the daily logs (writable/logs/log-*.log) older
 *                                    than N days (default 30, 0 = keep); --log-days=N
 *                                    overrides it for one run
 * Plus an orphan sweep: files in writable/uploads/tickets that no message
 * references and that are older than 7 days, and the scheduler's log
 * (writable/logs/cron.log) moved to cron.log.1 once it passes 5 MB.
 *
 * plan() is shared with the admin tab so "what would be purged" and "what is
 * purged" can never disagree.
 */
class Retention extends BaseCommand
{
    public const ORPHAN_DAYS      = 7;
    public const LOG_DAYS_DEFAULT = 30;
    public const CRON_LOG_MAX     = 5 * 1024 * 1024;
    public const SETTING_KEYS     = [
        'retention_closed_days', 'retention_purge_attachments', 'retention_audit_days',
        'retention_webhook_delivery_days', 'retention_notification_days', 'retention_log_days',
    ];

    /**
     * Tables holding rows that belong to a ticket, keyed by their ticket column.
     */
    private const DEPENDENTS = [
        'ticket_messages' => 'ticket_id', 'ticket_tasks' => 'ticket_id', 'ticket_time_entries' => 'ticket_id',
        'ticket_watchers' => 'ticket_id', 'ticket_approvals' => 'ticket_id', 'ticket_field_values' => 'ticket_id',
        'ticket_assets'   => 'ticket_id', 'notifications' => 'ticket_id', 'automation_runs' => 'ticket_id',
        'automation_log'  => 'ticket_id',
    ];

    protected $group       = 'TicketHub';
    protected $name        = 'tickethub:retention';
    protected $description = 'Purges closed tickets, audit rows, webhook deliveries, read notifications and orphaned uploads per the retention settings, and old log files.';
    protected $usage       = 'tickethub:retention [--dry-run] [--log-days=<days>]';
    protected $options     = [
        '--dry-run'  => 'Report what would be removed without deleting anything.',
        '--log-days' => 'Keep the daily log files this many days (overrides the retention_log_days setting, default 30; 0 = keep).',
    ];

    /**
     * writable/ as seen by this command. Tests point it at a scratch directory
     * so a run never touches the real uploads and logs.
     *
     * @internal
     */
    public static ?string $writablePath = null;

    /**
     * Current settings as ints.
     */
    public static function settings(): array
    {
        return [
            'closed_days'       => max(0, (int) Settings::get('retention_closed_days', '0')),
            'purge_attachments' => Settings::get('retention_purge_attachments', '0') === '1',
            'audit_days'        => max(0, (int) Settings::get('retention_audit_days', '0')),
            'webhook_days'      => max(0, (int) Settings::get('retention_webhook_delivery_days', '0')),
            'notification_days' => max(0, (int) Settings::get('retention_notification_days', '0')),
            'log_days'          => max(0, (int) Settings::get('retention_log_days', (string) self::LOG_DAYS_DEFAULT)),
        ];
    }

    private static function writable(string $sub): string
    {
        return rtrim(self::$writablePath ?? WRITEPATH, '\\/') . DIRECTORY_SEPARATOR . $sub;
    }

    /**
     * What a run would remove right now. Returns counts plus the ticket ids and
     * orphan file names so run() can act on exactly what was reported.
     */
    public static function plan(?int $logDays = null): array
    {
        $db = db_connect();
        $s  = self::settings();
        if ($logDays !== null) {
            $s['log_days'] = max(0, $logDays);
        }
        $cutoff = static fn (int $days) => date('Y-m-d H:i:s', time() - $days * 86400);
        $plan   = [
            'settings'     => $s,
            'tickets'      => 0, 'ticket_ids' => [], 'messages' => 0, 'attachment_files' => 0, 'attachment_bytes' => 0,
            'audit_rows'   => 0, 'webhook_deliveries' => 0, 'notifications' => 0,
            'orphan_files' => [], 'orphan_bytes' => 0,
            'log_files'    => [], 'log_bytes' => 0, 'cron_log_bytes' => 0,
        ];

        if ($s['closed_days'] > 0) {
            $ids = array_map('intval', array_column(
                $db->table('tickets')->select('id')->where('status', TicketStatus::Closed->value)->where('updated_at <', $cutoff($s['closed_days']))->get()->getResultArray(),
                'id',
            ));
            $plan['ticket_ids'] = $ids;
            $plan['tickets']    = count($ids);
            if ($ids) {
                $plan['messages'] = (int) $db->table('ticket_messages')->whereIn('ticket_id', $ids)->countAllResults();

                foreach ($db->table('ticket_messages')->select('attachments')->whereIn('ticket_id', $ids)->where('attachments IS NOT NULL', null, false)->get()->getResultArray() as $m) {
                    foreach (json_decode($m['attachments'] ?? '[]', true) ?: [] as $a) {
                        if (! empty($a['f'])) {
                            $plan['attachment_files']++;
                            $plan['attachment_bytes'] += (int) ($a['s'] ?? 0);
                        }
                    }
                }
            }
        }
        if ($s['audit_days'] > 0) {
            $plan['audit_rows'] = (int) $db->table('audit_log')->where('created_at <', $cutoff($s['audit_days']))->countAllResults();
        }
        if ($s['webhook_days'] > 0) {
            $plan['webhook_deliveries'] = (int) $db->table('webhook_deliveries')->where('created_at <', $cutoff($s['webhook_days']))->countAllResults();
        }
        if ($s['notification_days'] > 0) {
            $plan['notifications'] = (int) $db->table('notifications')->where('read_at IS NOT NULL', null, false)
                ->where('created_at <', $cutoff($s['notification_days']))->countAllResults();
        }

        // Orphan sweep: on-disk files nothing references, older than a week.
        $dir = self::writable('uploads/tickets');
        if (is_dir($dir)) {
            $referenced = [];

            foreach ($db->table('ticket_messages')->select('attachments')->where('attachments IS NOT NULL', null, false)->where('attachments !=', '[]')->get()->getResultArray() as $m) {
                foreach (json_decode($m['attachments'] ?? '[]', true) ?: [] as $a) {
                    if (! empty($a['f'])) {
                        $referenced[$a['f']] = true;
                    }
                }
            }
            $limit = time() - self::ORPHAN_DAYS * 86400;

            foreach (scandir($dir) ?: [] as $f) {
                $path = $dir . DIRECTORY_SEPARATOR . $f;
                if ($f === '.' || $f === '..' || $f === 'index.html' || $f === '.htaccess' || ! is_file($path)) {
                    continue;
                }
                if (! isset($referenced[$f]) && filemtime($path) < $limit) {
                    $plan['orphan_files'][] = $f;
                    $plan['orphan_bytes'] += (int) filesize($path);
                }
            }
        }

        // Daily framework logs (log-YYYY-MM-DD.log): dated by name, which a
        // copy or restore cannot change; the file time only when unnamed.
        $logs = self::writable('logs');
        if ($s['log_days'] > 0 && is_dir($logs)) {
            $limit = strtotime('today') - $s['log_days'] * 86400;

            foreach (glob($logs . DIRECTORY_SEPARATOR . 'log-*.log') ?: [] as $path) {
                $f    = basename($path);
                $when = preg_match('/^log-(\d{4}-\d{2}-\d{2})\.log$/', $f, $m) ? strtotime($m[1]) : false;
                if ($when === false) {
                    $when = (int) filemtime($path);
                }
                if (is_file($path) && $when < $limit) {
                    $plan['log_files'][] = $f;
                    $plan['log_bytes'] += (int) filesize($path);
                }
            }
            sort($plan['log_files']);
        }
        $cron = $logs . DIRECTORY_SEPARATOR . 'cron.log';
        if (is_file($cron) && filesize($cron) > self::CRON_LOG_MAX) {
            $plan['cron_log_bytes'] = (int) filesize($cron);
        }

        return $plan;
    }

    public function run(array $params)
    {
        helper('tickethub');
        $dry     = array_key_exists('dry-run', $params) || CLI::getOption('dry-run') !== null;
        $logDays = SiteUrl::option('log-days', $params);
        if ($logDays !== null && ! ctype_digit($logDays)) {
            CLI::error('--log-days must be a whole number of days (0 = keep the logs).');

            return EXIT_USER_INPUT;
        }
        $db = db_connect();
        $p  = self::plan($logDays === null ? null : (int) $logDays);
        $s  = $p['settings'];

        $d = static fn (int $days) => $days ? $days . 'd' : 'keep';
        CLI::write(($dry ? '[dry run] ' : '') . 'Retention settings: closed tickets ' . $d($s['closed_days'])
            . ($s['closed_days'] ? ($s['purge_attachments'] ? ' (+attachments)' : ' (attachments kept)') : '')
            . ', audit ' . $d($s['audit_days']) . ', webhook deliveries ' . $d($s['webhook_days'])
            . ', read notifications ' . $d($s['notification_days']) . ', logs ' . $d($s['log_days']), 'yellow');

        $done   = [];
        $now    = date('Y-m-d H:i:s');
        $cutoff = static fn (int $days) => date('Y-m-d H:i:s', time() - $days * 86400);

        // 1. Closed tickets and everything hanging off them.
        if ($p['tickets']) {
            $ids = $p['ticket_ids'];
            // Their files are deleted, or, when the policy keeps them, moved to
            // uploads/retained/: once the messages are gone nothing references
            // them, and the orphan sweep would otherwise delete them a week later.
            $files = [];

            foreach ($db->table('ticket_messages')->select('attachments')->whereIn('ticket_id', $ids)->get()->getResultArray() as $m) {
                foreach (json_decode($m['attachments'] ?? '[]', true) ?: [] as $a) {
                    if (! empty($a['f']) && preg_match('/^[a-f0-9]{32}\.[a-z0-9]+$/i', $a['f'])) {
                        $files[] = $a['f'];
                    }
                }
            }
            if (! $dry) {
                foreach (array_chunk($ids, 500) as $chunk) {
                    foreach (self::DEPENDENTS as $table => $col) {
                        $db->table($table)->whereIn($col, $chunk)->delete();
                    }
                    $db->table('ticket_links')->whereIn('from_id', $chunk)->delete();
                    $db->table('ticket_links')->whereIn('to_id', $chunk)->delete();
                    $db->table('tickets')->whereIn('id', $chunk)->delete();
                }
                $removed = 0;
                $kept    = self::writable('uploads/retained');
                if (! $s['purge_attachments'] && $files && ! is_dir($kept)) {
                    @mkdir($kept, 0750, true);
                }

                foreach (array_unique($files) as $f) {
                    $path = self::writable('uploads/tickets/' . $f);
                    if (! is_file($path)) {
                        continue;
                    }
                    if ($s['purge_attachments'] ? @unlink($path) : @rename($path, $kept . DIRECTORY_SEPARATOR . $f)) {
                        $removed++;
                    }
                }
            } else {
                $removed = count(array_unique($files));
            }
            $done[] = $p['tickets'] . ' closed ticket(s) older than ' . $s['closed_days'] . ' days (' . $p['messages'] . ' messages'
                . ($s['purge_attachments'] ? ', ' . $removed . ' attachment file(s)' : ', ' . $removed . ' attachment file(s) kept in writable/uploads/retained') . ')';
        }

        // 2. Audit rows.
        if ($p['audit_rows']) {
            if (! $dry) {
                $db->table('audit_log')->where('created_at <', $cutoff($s['audit_days']))->delete();
            }
            $done[] = $p['audit_rows'] . ' audit row(s) older than ' . $s['audit_days'] . ' days';
        }

        // 3. Webhook deliveries.
        if ($p['webhook_deliveries']) {
            if (! $dry) {
                $db->table('webhook_deliveries')->where('created_at <', $cutoff($s['webhook_days']))->delete();
            }
            $done[] = $p['webhook_deliveries'] . ' webhook deliver(ies) older than ' . $s['webhook_days'] . ' days';
        }

        // 4. Read notifications.
        if ($p['notifications']) {
            if (! $dry) {
                $db->table('notifications')->where('read_at IS NOT NULL', null, false)->where('created_at <', $cutoff($s['notification_days']))->delete();
            }
            $done[] = $p['notifications'] . ' read notification(s) older than ' . $s['notification_days'] . ' days';
        }

        // 5. Orphaned uploads.
        if ($p['orphan_files']) {
            $n = 0;

            foreach ($p['orphan_files'] as $f) {
                if ($dry || @unlink(self::writable('uploads/tickets/' . $f))) {
                    $n++;
                }
            }
            $done[] = $n . ' orphaned upload(s) older than ' . self::ORPHAN_DAYS . ' days (' . number_format($p['orphan_bytes'] / 1024, 1) . ' KB)';
        }

        // 6. Old daily logs, and the scheduler's log once it gets large. A file
        // that cannot be removed is an error: the disk would keep filling up.
        $failed = [];
        if ($p['log_files']) {
            $n = 0;

            foreach ($p['log_files'] as $f) {
                if ($dry || @unlink(self::writable('logs/' . $f))) {
                    $n++;
                } else {
                    $failed[] = 'logs/' . $f;
                }
            }
            $done[] = $n . ' log file(s) older than ' . $s['log_days'] . ' days (' . number_format($p['log_bytes'] / 1024, 1) . ' KB)';
        }
        if ($p['cron_log_bytes']) {
            if ($dry || self::rotateCronLog()) {
                $done[] = 'cron.log (' . number_format($p['cron_log_bytes'] / 1048576, 1) . ' MB) moved to cron.log.1';
            } else {
                $failed[] = 'logs/cron.log';
            }
        }

        foreach ($failed as $f) {
            CLI::error('Could not remove writable/' . $f . ' — check the permissions of writable/logs.');
        }

        if (! $done) {
            if (! $failed) {
                CLI::write('Nothing to purge.', 'green');
            }

            return $failed ? EXIT_ERROR : EXIT_SUCCESS;
        }

        foreach ($done as $line) {
            CLI::write('• ' . ($dry ? 'would remove ' : 'removed ') . $line, $dry ? 'yellow' : 'green');
        }
        if (! $dry) {
            Audit::log('retention.run', implode('; ', $done), null);
            CLI::write('Retention run recorded in the audit log at ' . $now . '.', 'green');
        }

        return $failed ? EXIT_ERROR : EXIT_SUCCESS;
    }

    /**
     * Moves cron.log to cron.log.1 (replacing the previous one). Whatever
     * appends to cron.log next — the Docker scheduler, or `>>` in a crontab —
     * starts a new file.
     */
    public static function rotateCronLog(): bool
    {
        $log = self::writable('logs/cron.log');

        return is_file($log) && @rename($log, $log . '.1');
    }
}
