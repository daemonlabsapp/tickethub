<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Enums\TicketStatus;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use RuntimeException;
use Throwable;

/**
 * Executes structured automation rules.
 *
 * A rule = trigger (when_event) + conditions (ALL must match) + actions.
 *  - "Ticket is created" / "Ticket is updated": fired inline via event().
 *  - "Time is reached": evaluated by run() from `php spark tickets:cron`
 *    (or Admin → Run now); fires at most once per (rule, ticket).
 *
 * Condition fields: subject, description, category, priority, status, type,
 * source, group (name), tag, requester_email, hours_since_created,
 * hours_since_updated, hours_since_resolved, sla_pct.
 * Operators: contains, not_contains, equals, not_equals, starts_with, gte.
 *
 * Actions: set_status, set_priority, move_group, assign_agent, add_tag,
 * escalate, add_note, email_requester, email_agent.
 */
class AutomationEngine
{
    public const CONDITION_FIELDS = [
        'subject', 'description', 'category', 'priority', 'status', 'type', 'source',
        'group', 'tag', 'requester_email',
        'hours_since_created', 'hours_since_updated', 'hours_since_resolved', 'sla_pct',
    ];
    public const OPERATORS    = ['contains', 'not_contains', 'equals', 'not_equals', 'starts_with', 'gte'];
    public const ACTION_TYPES = ['set_status', 'set_priority', 'move_group', 'assign_agent', 'add_tag', 'escalate', 'add_note', 'email_requester', 'email_agent', 'email_template', 'webhook'];

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
        helper('tickethub');
    }

    // ---------- entry points ----------

    /**
     * Cron pass: evaluate all "Time is reached" rules. Returns action lines.
     */
    public function run(): array
    {
        $out   = [];
        $rules = $this->db->table('automations')->where('active', 1)->where('when_event', 'Time is reached')->get()->getResultArray();
        if (! $rules) {
            return $out;
        }
        // Open tickets are the working set. Closed history is only loaded for a
        // rule whose conditions actually look at closed tickets (auto-close after
        // N days resolved, "status equals Closed"...), and only once.
        $open   = $this->db->table('tickets')->whereIn('status', TH_OPEN_STATES)->get()->getResultArray();
        $closed = null;

        foreach ($rules as $rule) {
            $pool = $open;
            if ($this->targetsClosed($rule)) {
                $closed ??= $this->db->table('tickets')->whereIn('status', TicketStatus::FINISHED_STATES)->get()->getResultArray();
                $pool = array_merge($open, $closed);
            }
            // One query per rule, not one per (rule, ticket).
            $ran = array_fill_keys(array_map('intval', array_column(
                $this->db->table('automation_runs')->select('ticket_id')->where('rule_id', (int) $rule['id'])->get()->getResultArray(),
                'ticket_id',
            )), true);

            foreach ($pool as $t) {
                if (isset($ran[(int) $t['id']])) {
                    continue;
                }
                if (! $this->matches($rule, $t)) {
                    continue;
                }
                $summary = $this->execute($rule, $t);

                try {
                    $this->db->table('automation_runs')->insert([
                        'rule_id' => $rule['id'], 'ticket_id' => $t['id'], 'created_at' => date('Y-m-d H:i:s'),
                    ]);
                } catch (DatabaseException) {
                    // A concurrent pass got here first; the unique key did its job.
                }

                try {
                    $this->dispatchWebhooks('Time is reached', (int) $t['id'], $this->watchesSla($rule) ? ['ticket.sla_warning'] : []);
                } catch (Throwable $e) {
                    // Deliberately broad: a webhook problem must not stop the time pass.
                    log_message('error', 'Webhook dispatch failed: {msg}', ['msg' => $e->getMessage()]);
                }
                $out[] = $t['code'] . ' — "' . $rule['name'] . '": ' . $summary;
            }
        }

        return $out;
    }

    /**
     * Is this time rule an SLA warning, i.e. does it test "% of SLA used"?
     */
    private function watchesSla(array $rule): bool
    {
        foreach (json_decode($rule['conditions'] ?? '[]', true) ?: [] as $c) {
            if (($c['field'] ?? '') === 'sla_pct') {
                return true;
            }
        }

        return false;
    }

    /**
     * Does a time rule mean to look at resolved/closed tickets? Only when a
     * condition names one of those statuses, or measures time since resolution.
     */
    private function targetsClosed(array $rule): bool
    {
        foreach (json_decode($rule['conditions'] ?? '[]', true) ?: [] as $c) {
            $field = $c['field'] ?? '';
            if ($field === 'hours_since_resolved') {
                return true;
            }
            if ($field === 'status') {
                $v  = mb_strtolower(trim((string) ($c['value'] ?? '')));
                $op = $c['op'] ?? '';
                // "status equals Resolved" targets closed; "status not_equals Open"
                // would too. Anything mentioning a closed state, or negating an
                // open one, gets the full pool.
                if (in_array($v, ['resolved', 'closed'], true) || in_array($op, ['not_equals', 'not_contains'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Event pass for one ticket (Ticket is created / Ticket is updated).
     */
    public function event(string $trigger, int $ticketId): array
    {
        $out   = [];
        $rules = $this->db->table('automations')->where('active', 1)->where('when_event', $trigger)->get()->getResultArray();

        foreach ($rules as $rule) {
            // Re-read inside the loop so later rules see earlier rules' changes.
            $t = $this->db->table('tickets')->where('id', $ticketId)->get()->getRowArray();
            if (! $t || ! $this->matches($rule, $t)) {
                continue;
            }
            $out[] = $t['code'] . ' — "' . $rule['name'] . '": ' . $this->execute($rule, $t);
        }

        // Outbound webhooks see the ticket after the rules have had their say.
        // Wrapped so a webhook problem never breaks the action that fired it.
        try {
            $this->dispatchWebhooks($trigger, $ticketId);
        } catch (Throwable $e) {
            // Deliberately broad: see above.
            log_message('error', 'Webhook dispatch failed: {msg}', ['msg' => $e->getMessage()]);
        }

        return $out;
    }

    /**
     * Send ticket.<event> to subscribed webhook endpoints. The base event is the
     * normalised trigger (ticket.created / ticket.updated); on an update the
     * specific thing that just happened (resolved, closed, assigned, replied,
     * escalated) is derived from the ticket row and the newest message written
     * in the last few seconds, so subscribers can listen for just that.
     */
    private function dispatchWebhooks(string $trigger, int $ticketId, array $also = []): void
    {
        $t = $this->db->table('tickets')->where('id', $ticketId)->get()->getRowArray();
        if (! $t) {
            return;
        }
        $base    = Webhooks::normalize($trigger);
        $payload = ['ticket' => Webhooks::ticketPayload($t)];
        Webhooks::dispatch($base, $payload);

        foreach ($also as $event) {
            Webhooks::dispatch($event, $payload);
        }

        // A time rule's actions (auto-close, escalate, assign) are reported the
        // same way as a person's.
        if ($base !== 'ticket.updated' && $base !== 'ticket.time_reached') {
            return;
        }
        // Messages written by the action that just fired (system notes, replies)
        // say what happened; each distinct thing becomes one derived event, and
        // recentlySent() stops the same one going out twice inside the window.
        $since = date('Y-m-d H:i:s', time() - 15);
        $extra = [];
        // An approval decision is known by its link to the approval row
        // (ticket_messages.approval_id), not by the wording of its note.
        $recent = $this->db->table('ticket_messages m')->select('m.*, a.status AS approval_status')
            ->join('ticket_approvals a', 'a.id = m.approval_id', 'left')
            ->where('m.ticket_id', $ticketId)->where('m.created_at >=', $since)->orderBy('m.id')
            ->get()->getResultArray();

        foreach ($recent as $m) {
            $body     = (string) $m['body'];
            $decision = $m['approval_status'] ?? null;
            if ($m['kind'] === 'reply') {
                $extra[] = 'ticket.replied';
            } elseif ($m['kind'] === 'system') {
                if ($decision === 'Approved') {
                    $extra[] = 'ticket.approved';
                } elseif ($decision === 'Rejected') {
                    $extra[] = 'ticket.rejected';
                } elseif (preg_match('/\b(Status changed to|status →|Resolved by|Marked as) ?Resolved\b|\bResolved\b.*\bby\b/i', $body) && $t['status'] === TicketStatus::Resolved->value) {
                    $extra[] = 'ticket.resolved';
                } elseif (preg_match('/\bClosed\b/', $body) && $t['status'] === TicketStatus::Closed->value) {
                    $extra[] = 'ticket.closed';
                } elseif (preg_match('/^(Assigned to|Auto-assigned to|Claimed by)|\bassigned to\b/i', $body) && ! empty($t['agent_id'])) {
                    $extra[] = 'ticket.assigned';
                } elseif (str_contains(strtolower($body), strtolower('escalat')) && (int) $t['escalated'] === 1) {
                    $extra[] = 'ticket.escalated';
                }
            }
        }
        if (! $recent && $t['status'] === TicketStatus::Resolved->value && ! empty($t['resolved_at']) && $t['resolved_at'] >= $since) {
            $extra[] = 'ticket.resolved'; // resolved without a note (e.g. an automation)
        }

        foreach (array_unique($extra) as $event) {
            if (! Webhooks::recentlySent($event, $t['code'])) {
                Webhooks::dispatch($event, $payload);
            }
        }
    }

    /**
     * POST the ticket to an external URL so automations can reach Slack, Teams,
     * PagerDuty or anything else that speaks HTTP. Guarded by the same outbound
     * URL check the admin integrations use, so a rule cannot be pointed at
     * localhost or cloud metadata.
     *
     * Failures are reported, never thrown: a dead endpoint must not stop the
     * rest of a rule from running.
     */
    private function postWebhook(string $url, array $t, array $requester, ?array $agent): string
    {
        $url = trim($url);
        if ($err = th_outbound_url_error($url)) {
            return 'webhook not sent (' . $err . ')';
        }

        $payload = [
            'event'  => 'automation',
            'ticket' => [
                'code'     => $t['code'], 'subject' => $t['subject'], 'status' => $t['status'],
                'priority' => $t['priority'], 'type' => $t['type'], 'category' => $t['category'],
                'url'      => site_url('app/tickets/' . $t['code']),
            ],
            'requester' => ['name' => $requester['name'] ?? null, 'email' => $requester['email'] ?? null],
            'agent'     => $agent ? ['name' => $agent['name'], 'email' => $agent['email']] : null,
            'sent_at'   => date('c'),
        ];

        try {
            $res = th_outbound_post($url, (string) json_encode($payload), [
                'Content-Type' => 'application/json',
                'User-Agent'   => 'TicketHub-Automation/1.0',
            ], 5);
            if ($res['status'] === null) {
                throw new RuntimeException((string) $res['error']);
            }
            $code = $res['status'];

            return $code >= 200 && $code < 300
                ? 'webhook delivered (' . $code . ')'
                : 'webhook rejected (HTTP ' . $code . ')';
        } catch (Throwable $e) {
            // Deliberately broad: a dead endpoint is reported in the summary, never thrown.
            log_message('error', 'Webhook to {url} failed: {msg}', ['url' => $url, 'msg' => $e->getMessage()]);

            return 'webhook failed (' . mb_substr($e->getMessage(), 0, 60) . ')';
        }
    }

    // ---------- condition evaluation ----------

    private function matches(array $rule, array $t): bool
    {
        $conditions = json_decode($rule['conditions'] ?? '[]', true) ?: [];

        foreach ($conditions as $c) {
            if (! $this->test($c['field'] ?? '', $c['op'] ?? '', (string) ($c['value'] ?? ''), $t)) {
                return false;
            }
        }

        return true; // no conditions = match everything
    }

    private function fieldValue(string $field, array $t): float|string|null
    {
        switch ($field) {
            case 'subject':   return $t['subject'];

            case 'category':  return $t['category'];

            case 'priority':  return $t['priority'];

            case 'status':    return $t['status'];

            case 'type':      return $t['type'];

            case 'source':    return $t['source'];

            case 'description':
                $m = $this->db->table('ticket_messages')->where('ticket_id', $t['id'])->where('kind', 'description')->get()->getRowArray();

                return $m['body'] ?? '';

            case 'group':
                $g = $this->db->table('groups')->where('id', $t['group_id'])->get()->getRowArray();

                return $g['name'] ?? '';

            case 'tag':
                return implode(' ', json_decode($t['tags'] ?? '[]', true) ?: []);

            case 'requester_email':
                $u = $this->db->table('users')->where('id', $t['requester_id'])->get()->getRowArray();

                return $u['email'] ?? '';

            case 'hours_since_created':
                return (time() - strtotime($t['created_at'])) / 3600;

            case 'hours_since_updated':
                return (time() - strtotime($t['updated_at'])) / 3600;

            case 'hours_since_resolved':
                return $t['resolved_at'] ? (time() - strtotime($t['resolved_at'])) / 3600 : null;

            case 'sla_pct':
                // Same clock the UI shows: business hours and stop-the-clock
                // pauses are respected, so a warning does not fire over a weekend.
                return th_sla($t)['pct'];

            default:
                return null;
        }
    }

    private function test(string $field, string $op, string $value, array $t): bool
    {
        $actual = $this->fieldValue($field, $t);
        if ($actual === null) {
            return false;
        }

        if ($op === 'gte') {
            return is_numeric($value) && (float) $actual >= (float) $value;
        }

        $a = mb_strtolower((string) $actual);
        $v = mb_strtolower(trim($value));

        return match ($op) {
            'contains'     => $v !== '' && str_contains($a, $v),
            'not_contains' => ! str_contains($a, $v),
            'equals'       => $a === $v,
            'not_equals'   => $a !== $v,
            'starts_with'  => $v !== '' && str_starts_with($a, $v),
            default        => false,
        };
    }

    // ---------- action execution ----------

    private function execute(array $rule, array $t): string
    {
        $actions = json_decode($rule['actions'] ?? '[]', true) ?: [];
        $now     = date('Y-m-d H:i:s');
        $upd     = ['updated_at' => $now];
        $done    = [];
        $to      = null; // a set_status target, applied with the rest below

        $requester = $this->db->table('users')->where('id', $t['requester_id'])->get()->getRowArray() ?? [];
        $agent     = $t['agent_id'] ? $this->db->table('users')->where('id', $t['agent_id'])->get()->getRowArray() : null;
        $vars      = Mailer::vars($t, $requester, $agent);

        foreach ($actions as $a) {
            $type  = $a['type'] ?? '';
            $value = (string) ($a['value'] ?? '');

            switch ($type) {
                case 'set_status':
                    // The same approval rules as a person: a rule cannot finish a
                    // request still awaiting approval, nor reopen a rejected one.
                    if (TicketTransitions::approvalBlocks((int) $t['id'], $value)) {
                        $done[] = 'status unchanged (waiting on an approval)';
                        break;
                    }
                    if (TicketTransitions::rejectedBlocks($t, $value)) {
                        $done[] = 'status unchanged (rejected request)';
                        break;
                    }
                    if (isset(TH_STATUS[$value])) {
                        $to     = $value;
                        $done[] = 'status → ' . $value;
                    }
                    break;

                case 'set_priority':
                    if (isset(TH_PRIORITY[$value])) {
                        $upd['priority'] = $value;
                        $done[]          = 'priority → ' . $value;
                    }
                    break;

                case 'move_group':
                    $g = $this->db->table('groups')->where('id', (int) $value)->get()->getRowArray();
                    if ($g) {
                        $upd['group_id'] = (int) $value;
                        $done[]          = 'moved to ' . $g['name'];
                    }
                    break;

                case 'assign_agent':
                    $u = $this->db->table('users')->where('id', (int) $value)->where('active', 1)->get()->getRowArray();
                    if ($u) {
                        $upd['agent_id'] = (int) $value;
                        $agent           = $u;
                        $done[]          = 'assigned to ' . $u['name'];
                    }
                    break;

                case 'add_tag':
                    $tag = strtolower(preg_replace('/\s+/', '-', trim($value)));
                    if ($tag !== '') {
                        $tags = json_decode($t['tags'] ?? '[]', true) ?: [];
                        if (! in_array($tag, $tags, true)) {
                            $tags[]      = $tag;
                            $upd['tags'] = json_encode($tags);
                            $done[]      = 'tagged "' . $tag . '"';
                        }
                    }
                    break;

                case 'escalate':
                    if (! (int) $t['escalated']) {
                        $upd['escalated'] = 1;
                        $done[]           = 'escalated';
                    }
                    break;

                case 'add_note':
                    $this->db->table('ticket_messages')->insert([
                        'ticket_id' => $t['id'], 'kind' => 'note', 'user_id' => null,
                        'body'      => strtr($value, $vars), 'attachments' => '[]', 'created_at' => $now,
                    ]);
                    $done[] = 'note added';
                    break;

                case 'email_requester':
                    if (! empty($requester['email'])) {
                        $done[] = service('mailer')->send($requester['email'], strtr('Update on {{ticket.id}} — {{ticket.subject}}', $vars), strtr($value, $vars))
                            ? 'emailed requester'
                            : 'email to requester NOT sent (mail off or refused)';
                    }
                    break;

                case 'email_agent':
                    if (! empty($agent['email'])) {
                        $done[] = service('mailer')->send($agent['email'], strtr('{{ticket.id}} needs attention — {{ticket.subject}}', $vars), strtr($value, $vars))
                            ? 'emailed assignee'
                            : 'email to assignee NOT sent (mail off or refused)';
                    } else {
                        $done[] = 'no assignee to email';
                    }
                    break;

                case 'webhook':
                    $done[] = $this->postWebhook($value, $t, $requester, $agent);
                    break;

                case 'email_template':
                    // Subject/body come from Admin → Email templates, so admins can edit them.
                    $tpl = $this->db->table('email_templates')->where('id', (int) $value)->where('active', 1)->get()->getRowArray();
                    if (! $tpl) {
                        $done[] = 'email template missing or disabled';
                        break;
                    }
                    // Same addressing rules as the trigger-event mail, so a
                    // template reads the same whichever path sends it.
                    $to = Mailer::recipients($tpl, $t, $requester, $agent);
                    if ($to) {
                        $subject = strtr($tpl['subject'], $vars);
                        $body    = strtr($tpl['body'] ?: ($subject . "\n\n" . site_url('portal/tickets/' . $t['code'])), $vars);
                        $sent    = 0;

                        foreach ($to as $addr) {
                            $sent += service('mailer')->send($addr, $subject, $body) ? 1 : 0;
                        }
                        // Report what actually left. Saying "sent" while SMTP is off
                        // makes the cron log useless for diagnosing silent mail.
                        $done[] = $sent > 0
                            ? 'sent template "' . $tpl['name'] . '" to ' . $sent . ' recipient' . ($sent === 1 ? '' : 's')
                            : 'template "' . $tpl['name'] . '" NOT sent (SMTP off or refused) — ' . count($to) . ' recipient' . (count($to) === 1 ? '' : 's') . ' resolved';
                    } else {
                        $done[] = 'template "' . $tpl['name'] . '" has no reachable ' . strtolower($tpl['recipient']);
                    }
                    break;
            }
        }

        if ($to !== null || count($upd) > 1) {
            // The rule's own summary note (below) says what happened, and the
            // caller (event() / run()) sends the webhooks.
            (new TicketTransitions())->change($t, $to ?? $t['status'], null, [
                'set'    => $upd, 'now' => $now, 'guard' => false, 'note' => false,
                'notify' => false, 'automations' => false,
            ]);
        }
        if (! empty($upd['agent_id']) && (int) $upd['agent_id'] !== (int) ($t['agent_id'] ?? 0)) {
            TicketIntake::notifyUsers(
                [(int) $upd['agent_id']],
                'assigned',
                $t['code'] . ' assigned to you by automation "' . $rule['name'] . '"',
                site_url('app/tickets/' . $t['code']),
                (int) $t['id'],
                null,
                $t['subject'],
            );
        }
        if (! empty($upd['escalated'])) {
            // Same promise as the Escalate button: supervisors and the assignee hear about it.
            TicketIntake::notifyEscalation(array_merge($t, $upd), null, 'Escalated by automation "' . $rule['name'] . '"');
        }
        $summary = $done ? implode(', ', $done) : 'no applicable changes';
        $this->db->table('ticket_messages')->insert([
            'ticket_id'   => $t['id'], 'kind' => 'system', 'user_id' => null,
            'body'        => 'Automation "' . $rule['name'] . '": ' . $summary,
            'attachments' => '[]', 'created_at' => $now,
        ]);
        $this->db->query('UPDATE automations SET runs = runs + 1 WHERE id = ?', [$rule['id']]);
        $this->db->table('automation_log')->insert([
            'kind'          => 'automation', 'rule_id' => $rule['id'], 'rule_name' => $rule['name'],
            'ticket_id'     => $t['id'], 'ticket_code' => $t['code'],
            'trigger_event' => $rule['when_event'], 'summary' => mb_substr($summary, 0, 500),
            'created_at'    => $now,
        ]);

        return $summary;
    }
}
