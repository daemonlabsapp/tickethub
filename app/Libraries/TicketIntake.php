<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Enums\Role;
use App\Enums\TicketStatus;
use App\Libraries\Mail\MimeMessage;
use App\Models\TicketModel;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use DateInvalidTimeZoneException;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

/**
 * Canonical ticket creation + email intake, shared by controllers,
 * the inbound webhook, and the Graph mailbox poller.
 */
class TicketIntake
{
    /**
     * Name of the MySQL advisory lock serialising code generation + insert.
     */
    public const CODE_LOCK = 'tickethub_code';

    /**
     * Most bytes a message body may hold. The column is TEXT (65,535 bytes);
     * the database is not in strict mode, so a longer body would be cut
     * silently, and the mail it triggers would be built from megabytes.
     */
    public const BODY_MAX_BYTES = 60000;

    /**
     * At most this many attachments are kept from one email.
     */
    public const MAIL_MAX_FILES = 20;

    /**
     * At most this many bytes of attachments are kept from one email.
     */
    public const MAIL_MAX_BYTES = 40 * 1024 * 1024;

    private BaseConnection $db;

    /**
     * Inbound attachments refused since the last takeRefusedAttachments(): [['name' => ..., 'reason' => ...]].
     */
    private static array $refused = [];

    /**
     * Attachments kept, and their bytes, since the last takeRefusedAttachments().
     */
    private static int $keptFiles = 0;

    private static int $keptBytes = 0;

    public function __construct(private ?int $actorId = null)
    {
        $this->db = db_connect();
        helper('tickethub');
    }

    private function userById(?int $id): ?array
    {
        return $id ? $this->db->table('users')->where('id', $id)->get()->getRowArray() : null;
    }

    /**
     * Next free code for a type. Only meaningful while the caller holds
     * CODE_LOCK: two requests reading MAX(code) at the same instant otherwise
     * both get the same number and the second insert hits the unique key.
     */
    public static function nextTicketCode(string $type): string
    {
        $prefix = $type === 'Incident' ? 'INC' : 'SR';
        $row    = db_connect()->query(
            "SELECT MAX(CAST(SUBSTRING_INDEX(code,'-',-1) AS UNSIGNED)) AS n FROM tickets WHERE code LIKE ?",
            [$prefix . '-%'],
        )->getRowArray();
        $n = (int) ($row['n'] ?? 0);
        if ($n === 0) {
            $n = $prefix === 'INC' ? 2100 : 4400;
        }

        return $prefix . '-' . ($n + 1);
    }

    /**
     * Run $fn while holding the code lock. Waits up to 5 s; if the lock cannot
     * be had (or the server has no GET_LOCK) the work still runs — the unique
     * key on tickets.code is the last line of defence and insertLocked()
     * retries once on a duplicate.
     */
    public static function withCodeLock(callable $fn): mixed
    {
        $db   = db_connect();
        $held = false;

        try {
            $row  = $db->query('SELECT GET_LOCK(?, 5) AS got', [self::CODE_LOCK])->getRowArray();
            $held = (int) ($row['got'] ?? 0) === 1;
            if (! $held) {
                log_message('warning', 'TicketIntake: could not obtain the ticket-code lock within 5 s; proceeding unlocked.');
            }
        } catch (DatabaseException $e) {
            log_message('warning', 'TicketIntake: GET_LOCK unavailable ({msg}); proceeding unlocked.', ['msg' => $e->getMessage()]);
        }

        try {
            return $fn();
        } finally {
            if ($held) {
                try {
                    $db->query('SELECT RELEASE_LOCK(?)', [self::CODE_LOCK]);
                } catch (DatabaseException) {
                    // connection gone — the lock died with it
                }
            }
        }
    }

    /**
     * Insert a ticket row with a freshly generated code, then $children($data)
     * (the rows that belong with it), as one transaction held under the code
     * lock: either all of it is stored or none of it. A duplicate code (only
     * possible when the lock could not be had) rolls the lot back and is
     * retried once with a new code.
     */
    private function insertLocked(array $data, ?callable $children = null): array
    {
        $tickets = new TicketModel();

        return self::withCodeLock(function () use ($data, $children, $tickets) {
            // Ends by returning the ticket or by throwing (the second duplicate too).
            for ($attempt = 0;; $attempt++) {
                $data['code'] = self::nextTicketCode($data['type']);
                $depth        = (int) $this->db->transDepth;
                // Throw on the first failed statement (CodeIgniter's default in
                // a transaction is to carry on and roll back at the end).
                $this->db->transException(true)->transBegin();

                try {
                    $data['id'] = $tickets->insertChecked($data);
                    if ($children !== null) {
                        $children($data);
                    }
                    // A failure that something below caught and ignored has
                    // already rolled the transaction back: do not report success.
                    if ((int) $this->db->transDepth !== $depth + 1) {
                        throw new RuntimeException('TicketIntake: the new ticket was rolled back part-way through.');
                    }
                    $this->db->transCommit();

                    return $data;
                } catch (Throwable $e) {
                    // Whatever failed (a refused row included) is rolled back and rethrown.
                    if ((int) $this->db->transDepth > $depth) {
                        $this->db->transRollback();
                    }
                    // In strict mode the failed status would otherwise stick to
                    // the connection and fail every later transaction on it.
                    $this->db->resetTransStatus();
                    $dup = str_contains($e->getMessage(), 'Duplicate') || $e->getCode() === 1062;
                    if (! $dup || $attempt === 1) {
                        throw $e;
                    }
                    log_message('warning', 'TicketIntake: duplicate code {code}, retrying once.', ['code' => $data['code']]);
                } finally {
                    $this->db->transException(false);
                }
            }
        });
    }

    // ---------- shared notification helpers (controllers + engine + intake) ----------

    /**
     * Persist an in-app notification for each user. Deduplicated, never throws,
     * and never notifies the actor about their own action.
     */
    public static function notifyUsers(array $userIds, string $kind, string $title, ?string $url = null, ?int $ticketId = null, ?int $actorId = null, string $body = ''): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if ($actorId) {
            $ids = array_values(array_filter($ids, static fn ($id) => $id !== $actorId));
        }
        if (! $ids) {
            return;
        }
        $now  = date('Y-m-d H:i:s');
        $rows = [];

        foreach ($ids as $id) {
            $rows[] = [
                'user_id' => $id, 'ticket_id' => $ticketId, 'kind' => mb_substr($kind, 0, 30),
                'title'   => mb_substr($title, 0, 160), 'body' => $body !== '' ? mb_substr($body, 0, 255) : null,
                'url'     => $url ? mb_substr($url, 0, 255) : null, 'created_at' => $now,
            ];
        }

        try {
            db_connect()->table('notifications')->insertBatch($rows);
        } catch (Throwable $e) {
            // Deliberately broad: a missed bell entry must never break the action it reports.
            log_message('error', 'notifyUsers failed: {msg}', ['msg' => $e->getMessage()]);
        }
    }

    /**
     * True when the ticket's most recent approval decision is a rejection. A
     * rejected service request must stay closed: reopening it (by an agent, a
     * portal reply, an email or an automation) would let it be fulfilled with
     * no approval at all.
     */
    public static function requestRejected(int $ticketId): bool
    {
        $last = db_connect()->table('ticket_approvals')->select('status')
            ->where('ticket_id', $ticketId)->orderBy('id', 'DESC')->limit(1)->get()->getRowArray();

        return ($last['status'] ?? '') === 'Rejected';
    }

    /**
     * Whether the requester may still reopen a finished ticket by replying:
     * resolved (not closed) within the admin's reopen window — the same
     * `inbound_reopen_days` setting email replies use — and not a rejected request.
     */
    public static function requesterCanReopen(array $t): bool
    {
        if (($t['status'] ?? '') !== TicketStatus::Resolved->value || empty($t['resolved_at'])) {
            return false;
        }
        $days = max(0, (int) Settings::get('inbound_reopen_days', '5'));

        return (time() - strtotime((string) $t['resolved_at'])) <= $days * 86400
            && ! self::requestRejected((int) $t['id']);
    }

    /**
     * User ids watching a ticket.
     */
    public static function watcherIds(int $ticketId): array
    {
        return array_map('intval', array_column(
            db_connect()->table('ticket_watchers')->select('user_id')->where('ticket_id', $ticketId)->get()->getResultArray(),
            'user_id',
        ));
    }

    /**
     * Supervisors and administrators in a group (active), as user rows.
     */
    public static function groupApprovers(?int $groupId): array
    {
        if (! $groupId) {
            return [];
        }

        return db_connect()->table('users')
            ->where('group_id', $groupId)->where('active', 1)
            ->whereIn('role', Role::MANAGERS)
            ->get()->getResultArray();
    }

    /**
     * Everything an escalation promises: email "Ticket escalated" to the group's
     * supervisors/administrators and the assignee, an in-app notification for
     * each, and the "updated" automation event. Shared by the escalate button
     * and the automation action so both keep the same promise.
     */
    public static function notifyEscalation(array $t, ?int $actorId = null, string $why = ''): void
    {
        $db        = db_connect();
        $requester = $db->table('users')->where('id', $t['requester_id'])->get()->getRowArray() ?? [];
        $agent     = ! empty($t['agent_id']) ? $db->table('users')->where('id', $t['agent_id'])->get()->getRowArray() : null;

        $targets = self::groupApprovers((int) ($t['group_id'] ?? 0));
        if ($agent) {
            $targets[] = $agent;
        }
        $emails = array_values(array_unique(array_filter(array_column($targets, 'email'))));
        $ids    = array_map('intval', array_column($targets, 'id'));

        try {
            service('mailer')->sendTemplate('Ticket escalated', $t, $requester, $agent, ['to' => $emails, 'message' => $why]);
        } catch (Throwable $e) {
            // Deliberately broad: a mail failure must never undo the escalation.
            log_message('error', 'Escalation mail failed: {msg}', ['msg' => $e->getMessage()]);
        }
        self::notifyUsers(
            $ids,
            'escalated',
            $t['code'] . ' escalated to ' . $t['priority'] . ' priority',
            site_url('app/tickets/' . $t['code']),
            (int) $t['id'],
            $actorId,
            $t['subject'],
        );

        // Never fatal (see fireUpdated()).
        TicketTransitions::fireUpdated((int) $t['id']);
    }

    /**
     * In-app notice to the assignee and watchers that a public reply landed.
     */
    public static function notifyReply(array $t, ?int $actorId, string $who): void
    {
        $ids = self::watcherIds((int) $t['id']);
        if (! empty($t['agent_id'])) {
            $ids[] = (int) $t['agent_id'];
        }
        self::notifyUsers($ids, 'reply', $who . ' replied on ' . $t['code'], site_url('app/tickets/' . $t['code']), (int) $t['id'], $actorId, $t['subject']);
    }

    /**
     * First-match-wins routing. Returns [group_id, agent_id|null, priority|null, description|null, rule|null].
     */
    private function route(string $subject, string $category, string $source): array
    {
        $rules = $this->db->table('routing_rules')->where('active', 1)->orderBy('position')->orderBy('id')->get()->getResultArray();

        foreach ($rules as $r) {
            $hit = match ($r['match_type']) {
                'Category'         => strcasecmp($r['match_value'], $category) === 0,
                'Subject contains' => mb_stripos($subject, $r['match_value']) !== false,
                'Source'           => strcasecmp($r['match_value'], $source) === 0,
                default            => false,
            };
            if ($hit) {
                $g    = $this->db->table('groups')->where('id', $r['group_id'])->get()->getRowArray();
                $desc = 'Routed to ' . ($g['name'] ?? '?') . ' (' . strtolower($r['match_type']) . ' "' . $r['match_value'] . '")';

                return [(int) $r['group_id'], $r['agent_id'] ? (int) $r['agent_id'] : null, $r['priority'] ?: null, $desc, $r];
            }
        }

        return [Groups::defaultId(true), null, null, null, null];
    }

    /**
     * The active agent in a group carrying the fewest open tickets. Routing has
     * always been able to name one fixed person; that concentrates work on
     * whoever was named when the rule was written, regardless of load.
     *
     * Ties break on the lowest id so the choice is stable and testable.
     */
    private function leastBusyIn(int $groupId): ?int
    {
        $rows = $this->db->query(
            'SELECT u.id, (
                 SELECT COUNT(*) FROM tickets t
                 WHERE t.agent_id = u.id AND t.status IN ?
             ) AS load_n
             FROM users u
             WHERE u.group_id = ? AND u.active = 1 AND u.role IN ?
             ORDER BY load_n ASC, u.id ASC
             LIMIT 1',
            [TicketStatus::OPEN_STATES, $groupId, Role::STAFF],
        )->getRowArray();

        return $rows ? (int) $rows['id'] : null;
    }

    /**
     * Is a message body longer than a ticket can hold?
     */
    public static function bodyTooLong(string $body): bool
    {
        return strlen($body) > self::BODY_MAX_BYTES;
    }

    /**
     * $body cut to what a ticket can hold, on a character boundary, saying so.
     */
    public static function fitBody(string $body): string
    {
        return self::bodyTooLong($body) ? mb_strcut($body, 0, self::BODY_MAX_BYTES - 40, 'UTF-8') . "\n\n[… message shortened]" : $body;
    }

    public function create(array $o): array
    {
        if (isset($o['body'])) {
            $o['body'] = self::fitBody((string) $o['body']);
        }
        $type     = $o['type'] ?? 'Incident';
        $priority = $o['priority'] ?? 'Medium';
        $groupId  = $o['group_id'] ?? null;
        $agentId  = $o['agent_id'] ?? null;
        $routedBy = null;

        $routedRule = null;
        $wasRouted  = false;
        if (! $groupId) {
            $wasRouted                                                        = true;
            [$groupId, $routedAgent, $routedPriority, $routedBy, $routedRule] = $this->route(
                (string) $o['subject'],
                (string) ($o['category'] ?? TicketValues::defaultCategory()),
                (string) ($o['source'] ?? 'Portal'),
            );
            $agentId ??= $routedAgent;
            if ($routedPriority) {
                $priority = $routedPriority;
            }
        }

        // A team passed in by the caller (a template, a follow-up) or named by a
        // rule can be gone by now; file the ticket with the default team rather
        // than fail on the foreign key.
        $groupId = Groups::existing((int) $groupId) ?? Groups::defaultId(true);

        // Nobody named by routing: hand it to whoever in the team has least on.
        // Off by default so existing behaviour is unchanged until switched on.
        $balanced = false;
        if (! $agentId && $groupId && Settings::get('auto_assign', '0') === '1') {
            $agentId  = $this->leastBusyIn((int) $groupId);
            $balanced = $agentId !== null;
        }

        [$fr, $res] = th_sla_targets($priority);
        // A catalog item advertises its own turnaround ("3 business days"). That is
        // a promise shown to the requester, so it overrides the priority default
        // rather than being decoration on the catalog card.
        if (! empty($o['sla'])) {
            $res = th_parse_duration((string) $o['sla'], $res);
        }
        $now       = date('Y-m-d H:i:s');
        $requester = $this->userById((int) $o['requester_id']);

        $data = [
            // Cut to the column, as the database used to do silently.
            'subject'      => mb_substr((string) $o['subject'], 0, TicketModel::SUBJECT_MAX),
            'requester_id' => $o['requester_id'],
            'agent_id'     => $agentId,
            'group_id'     => $groupId,
            'status'       => $o['status'] ?? TicketStatus::New->value,
            'priority'     => $priority,
            'type'         => $type,
            'category'     => $o['category'] ?? TicketValues::defaultCategory(),
            'source'       => $o['source'] ?? 'Portal',
            'site'         => $requester['site'] ?? '—',
            'tags'         => json_encode($o['tags'] ?? []),
            'escalated'    => 0,
            // Walked against the fulfilling group's calendar, so a 4-hour target
            // raised at 17:00 on a Friday lands Monday morning, not Saturday.
            'fr_due'     => date('Y-m-d H:i:s', th_due_at(time(), $fr, $groupId)),
            'res_due'    => date('Y-m-d H:i:s', th_due_at(time(), $res, $groupId)),
            'created_at' => $now,
            'updated_at' => $now,
        ];
        // The ticket and every row that belongs with it (description, Cc,
        // system notes, routing log) are written in one transaction under the
        // code lock: a failure part-way leaves nothing behind. Mail, in-app
        // notifications and automations (which fire webhooks) only run below,
        // once that has committed.
        $data = $this->insertLocked($data, function (array $t) use ($o, $now, $balanced, $agentId, $routedBy, $wasRouted, $groupId, $routedRule): void {
            $descRow = [
                'ticket_id' => $t['id'], 'kind' => 'description', 'user_id' => $o['requester_id'],
                'body'      => $o['body'], 'attachments' => json_encode($o['attachments'] ?? []), 'created_at' => $now,
            ];
            if (($o['format'] ?? '') === 'markdown') {
                $descRow['format'] = 'markdown';
            }
            if (! empty($o['message_id'])) {
                $descRow['message_id'] = mb_substr((string) $o['message_id'], 0, 255);
            }
            $this->db->table('ticket_messages')->insert($descRow);
            // Cc list ($o['cc'], already checked by the caller), stored before the
            // acknowledgement below goes out so it is copied on it too.
            if (! empty($o['cc']) && is_array($o['cc'])) {
                $copied = TicketCc::store((int) $t['id'], $o['cc'], $this->actorId ?: null);
                if ($copied) {
                    $this->db->table('ticket_messages')->insert([
                        'ticket_id' => $t['id'], 'kind' => 'system', 'user_id' => null,
                        'body'      => 'Copied (Cc): ' . implode(', ', $copied), 'attachments' => '[]', 'created_at' => $now,
                    ]);
                }
            }
            if ($balanced) {
                $this->db->table('ticket_messages')->insert([
                    'ticket_id'   => $t['id'], 'kind' => 'system', 'user_id' => null,
                    'body'        => 'Auto-assigned to ' . ($this->userById((int) $agentId)['name'] ?? '?') . ' (fewest open tickets)',
                    'attachments' => '[]', 'created_at' => $now,
                ]);
            }
            if ($routedBy) {
                $this->db->table('ticket_messages')->insert([
                    'ticket_id' => $t['id'], 'kind' => 'system', 'user_id' => null,
                    'body'      => $routedBy, 'attachments' => '[]', 'created_at' => $now,
                ]);
            }
            if ($wasRouted) {
                $g = $this->db->table('groups')->where('id', $groupId)->get()->getRowArray();
                $this->db->table('automation_log')->insert([
                    'kind'          => 'routing',
                    'rule_id'       => $routedRule['id'] ?? null,
                    'rule_name'     => $routedRule ? ($routedRule['match_type'] . ' "' . $routedRule['match_value'] . '"') : '(fallback team)',
                    'ticket_id'     => $t['id'], 'ticket_code' => $t['code'],
                    'trigger_event' => 'Ticket is created',
                    'summary'       => 'placed in ' . ($g['name'] ?? '?')
                        . ($routedRule && $routedRule['priority'] ? ', priority ' . $routedRule['priority'] : '')
                        . ($routedRule && $routedRule['agent_id'] ? ', auto-assigned' : ''),
                    'created_at' => $now,
                ]);
            }
        });

        try {
            $mailer = service('mailer');
            $mailer->sendTemplate('Ticket created', $data, $requester ?? [], $agentId ? $this->userById($agentId) : null);
            if ($agentId && $agentId !== ($this->actorId ?: 0)) {
                $mailer->sendTemplate('Ticket assigned', $data, $requester ?? [], $this->userById($agentId));
            }
        } catch (Throwable $e) {
            // Deliberately broad: the ticket is stored; a mail failure must not fail the intake.
            log_message('error', 'TicketIntake notify failed: {msg}', ['msg' => $e->getMessage()]);
        }
        if ($agentId) {
            self::notifyUsers([(int) $agentId], 'assigned', $data['code'] . ' assigned to you', site_url('app/tickets/' . $data['code']), (int) $data['id'], $this->actorId, $data['subject']);
        }

        try {
            (new AutomationEngine())->event('Ticket is created', (int) $data['id']);
        } catch (Throwable $e) {
            // Deliberately broad: automations (and the webhooks after them) must not fail the intake.
            log_message('error', 'Automation event failed: {msg}', ['msg' => $e->getMessage()]);
        }

        return $data;
    }

    /**
     * Store raw attachment bytes (from email intake, where there is no upload).
     * Returns the {n,f,s} descriptor used by ticket_messages.attachments, or null.
     */
    public static function storeRawAttachment(string $filename, string $bytes): ?array
    {
        // A sender's file name is display text only: no path, no control characters.
        $filename = UploadName::clean($filename, 'attachment');
        $ext      = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (! in_array($ext, Attachments::ALLOWED, true)) {
            self::refuseAttachment($filename, 'file type not allowed');

            return null;
        }
        if (strlen($bytes) > Attachments::MAX_BYTES) {
            self::refuseAttachment($filename, 'larger than ' . intdiv(Attachments::MAX_BYTES, 1024 * 1024) . ' MB');

            return null;
        }
        // One email cannot fill the disk: a cap on files and bytes per message.
        if (self::$keptFiles >= self::MAIL_MAX_FILES) {
            self::refuseAttachment($filename, 'more than ' . self::MAIL_MAX_FILES . ' attachments in one email');

            return null;
        }
        if (self::$keptBytes + strlen($bytes) > self::MAIL_MAX_BYTES) {
            self::refuseAttachment($filename, 'the email\'s attachments exceed ' . intdiv(self::MAIL_MAX_BYTES, 1024 * 1024) . ' MB in all');

            return null;
        }
        $dir = Attachments::dir();
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $stored = bin2hex(random_bytes(16)) . '.' . $ext;
        if (file_put_contents($dir . DIRECTORY_SEPARATOR . $stored, $bytes) === false) {
            log_message('error', 'Inbound attachment "{f}" could not be written to {dir}.', ['f' => $filename, 'dir' => $dir]);
            self::refuseAttachment($filename, 'could not be saved');

            return null;
        }

        self::$keptFiles++;
        self::$keptBytes += strlen($bytes);

        return ['n' => mb_substr($filename, 0, 150), 'f' => $stored, 's' => strlen($bytes)];
    }

    /**
     * Record an inbound attachment that was not kept (wrong type, too big,
     * unreadable…). inboundEmail() turns the list into a system note on the
     * ticket, so the drop is visible rather than silent.
     */
    public static function refuseAttachment(string $filename, string $reason): void
    {
        self::$refused[] = ['name' => $filename, 'reason' => $reason];
        log_message('warning', 'Inbound attachment "{f}" not kept — {why}.', ['f' => self::cleanAttachmentName($filename), 'why' => $reason]);
    }

    /**
     * The refusals recorded so far, clearing the list.
     */
    public static function takeRefusedAttachments(): array
    {
        $out             = self::$refused;
        self::$refused   = [];
        self::$keptFiles = 0; // the next message starts afresh
        self::$keptBytes = 0;

        return $out;
    }

    /**
     * Pure: the system-note text for refused attachments, or '' when none.
     * Names are flattened to one printable line and shortened; at most $max
     * are listed. The note is plain text and escaped where it is shown.
     */
    public static function refusedAttachmentsNote(array $refused, int $max = 5): string
    {
        $n = count($refused);
        if ($n === 0) {
            return '';
        }
        $items = [];

        foreach (array_slice($refused, 0, $max) as $r) {
            $items[] = self::cleanAttachmentName((string) ($r['name'] ?? '')) . ' (' . ($r['reason'] ?? 'not kept') . ')';
        }
        $more = $n > $max ? ' and ' . ($n - $max) . ' more' : '';

        return $n . ($n === 1 ? ' attachment wasn\'t kept: ' : ' attachments weren\'t kept: ') . implode(', ', $items) . $more;
    }

    /**
     * One printable line, at most 80 characters; "(unnamed)" when nothing is left.
     */
    private static function cleanAttachmentName(string $name): string
    {
        // Not valid UTF-8: keep the printable ASCII only.
        $name = trim(preg_replace('/[\p{C}\s]+/u', ' ', $name) ?? (string) preg_replace('/[^\x21-\x7E]+/', ' ', $name));
        if ($name === '') {
            return '(unnamed)';
        }

        return mb_strlen($name) > 80 ? mb_substr($name, 0, 79) . '…' : $name;
    }

    // ---------- email hygiene ----------

    /**
     * Cut the quoted history off an email reply: everything from the first
     * "On ... wrote:" line, a forwarded "From:" header block, an Outlook
     * "-----Original Message-----" divider, or the first run of ">" lines.
     */
    public static function stripQuotedHistory(string $text): string
    {
        $lines = preg_split('/\r?\n/', $text) ?: [];
        $keep  = [];
        $n     = count($lines);

        for ($i = 0; $i < $n; $i++) {
            $line = $lines[$i];
            $trim = trim($line);
            if (preg_match('/^-{2,}\s*Original Message\s*-{2,}$/i', $trim)
                || preg_match('/^_{5,}$/', $trim)
                || preg_match('/^On .{5,200}wrote:\s*$/su', $trim)
                || preg_match('/^(Le|Am|El) .{5,200}(a écrit|schrieb|escribió)\s*:\s*$/su', $trim)) {
                break;
            }
            // "On <date>, <name> wrote:" wrapped over two lines by the client.
            if (preg_match('/^On .{5,200}$/s', $trim) && $i + 1 < $n && preg_match('/wrote:\s*$/', trim($lines[$i + 1]))) {
                break;
            }
            // A forwarded/quoted header block: From: followed within a few lines by Sent:/Date:/To:/Subject:.
            if (preg_match('/^\*?From:\*?\s/i', $trim)) {
                $block = implode("\n", array_slice($lines, $i, 5));
                if (preg_match('/^\*?(Sent|Date|To|Subject):\*?\s/mi', $block)) {
                    break;
                }
            }
            if (str_starts_with($trim, '>')) {
                // Skip the quoted run, keep anything a top-poster wrote after it.
                while ($i < $n && (str_starts_with(trim($lines[$i]), '>') || trim($lines[$i]) === '')) {
                    $i++;
                }
                $i--;

                continue;
            }
            $keep[] = $line;
        }

        return trim(implode("\n", $keep));
    }

    /**
     * The new part of an emailed reply to a ticket: the quoted history cut
     * off (stripQuotedHistory). A forward is kept whole, because the
     * forwarded mail is the point of it, and so is a reply whose new part
     * would come out empty (an unusual quoting style is better kept than lost).
     */
    public static function replyText(string $text, string $subject): string
    {
        if (self::isForward($text, $subject)) {
            return trim($text);
        }
        $new = self::stripQuotedHistory($text);

        return $new !== '' ? $new : trim($text);
    }

    /**
     * Pure: does this mail forward another one (Fwd:/FW: subject or a client's forward divider)?
     */
    public static function isForward(string $text, string $subject): bool
    {
        // Only a leading forward prefix: "Re: Fwd: …" is a reply in a thread that began with one.
        if (preg_match('/^\s*(?:fwd?|fw|tr|wg|rv|enc)\s*:/iu', $subject)) {
            return true;
        }

        return (bool) preg_match('/^\s*(?:-{2,}\s*(?:Forwarded message|Message transféré|Weitergeleitete Nachricht|Mensaje reenviado)\s*-{2,}|Begin forwarded message:|Début du message réexpédié\s*:)\s*$/imu', $text);
    }

    /**
     * The workspace visibility rule, for a user row rather than a session.
     */
    public static function agentCanSee(array $user, array $t): bool
    {
        return TicketAccess::staffCanSee($user, $t);
    }

    // ---------- templates + recurring ----------

    /**
     * Raise a ticket from a template row: subject/body/type/priority/category/
     * group/agent come from the template, the task list is added afterwards.
     */
    public function createFromTemplate(array $tpl, int $requesterId, array $overrides = []): array
    {
        $t = $this->create($overrides + [
            'subject'      => $tpl['subject'], 'body' => $tpl['body'],
            'requester_id' => $requesterId,
            'type'         => $tpl['type'] ?: 'Incident', 'priority' => $tpl['priority'] ?: 'Medium',
            'category'     => $tpl['category'] ?: TicketValues::defaultCategory(),
            'group_id'     => $tpl['group_id'] ? (int) $tpl['group_id'] : null,
            'agent_id'     => $tpl['agent_id'] ? (int) $tpl['agent_id'] : null,
            'source'       => 'Portal',
        ]);
        self::addTemplateTasks((int) $t['id'], $tpl);

        return $t;
    }

    /**
     * Insert the template's task titles on a ticket (no owner).
     */
    public static function addTemplateTasks(int $ticketId, array $tpl): int
    {
        $tasks = json_decode((string) ($tpl['tasks'] ?? '[]'), true) ?: [];
        $rows  = [];

        foreach ($tasks as $title) {
            $title = trim((string) $title);
            if ($title !== '') {
                $rows[] = ['ticket_id' => $ticketId, 'title' => mb_substr($title, 0, 255), 'done' => 0, 'owner_id' => null];
            }
        }
        if ($rows) {
            db_connect()->table('ticket_tasks')->insertBatch($rows);
        }

        return count($rows);
    }

    /**
     * The run after $from for a schedule row, in the schedule's own timezone,
     * returned as a UTC "Y-m-d H:i:s". Weekly schedules land on `weekday`
     * (0 = Sunday … 6 = Saturday) and monthly ones on `day_of_month`,
     * clamped to the month's length; both at `at_time`.
     */
    public static function nextRun(array $r, ?DateTimeImmutable $from = null): string
    {
        try {
            $tz = new DateTimeZone($r['tz'] ?: 'UTC');
        } catch (DateInvalidTimeZoneException) {
            $tz = new DateTimeZone('UTC');
        }
        $from ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $local   = $from->setTimezone($tz);
        [$h, $m] = array_map('intval', explode(':', ($r['at_time'] ?: '09:00') . ':00'));
        $every   = $r['every'] ?: 'week';
        $step    = max(1, (int) ($r['interval'] ?? 1));

        $cand = $local->setTime($h, $m, 0);

        for ($guard = 0; $guard < 400; $guard++) {
            if ($every === 'week' && $r['weekday'] !== null && $r['weekday'] !== '') {
                $wd   = (int) $r['weekday'] % 7;
                $diff = ($wd - (int) $cand->format('w') + 7) % 7;
                $cand = $cand->modify('+' . $diff . ' days')->setTime($h, $m, 0);
            } elseif ($every === 'month' && $r['day_of_month'] !== null && $r['day_of_month'] !== '') {
                $dom  = min(max(1, (int) $r['day_of_month']), (int) $cand->format('t'));
                $cand = $cand->setDate((int) $cand->format('Y'), (int) $cand->format('n'), $dom)->setTime($h, $m, 0);
            }
            if ($cand > $local) {
                return $cand->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
            $cand = match ($every) {
                'day'   => $cand->modify('+' . $step . ' days'),
                'month' => $cand->setDate((int) $cand->format('Y'), (int) $cand->format('n') + $step, 1),
                default => $cand->modify('+' . (7 * $step) . ' days'),
            };
            $cand = $cand->setTime($h, $m, 0);
        }

        return $from->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * Raise every recurring ticket whose next_run_at has passed. Each row is
     * advanced in the same statement that claims it, so two overlapping runs
     * cannot both raise the same ticket; the cron lock is belt-and-braces.
     *
     * @return list<string> one line per action, for the cron report
     */
    public static function runDueRecurring(): array
    {
        $db = db_connect();
        helper('tickethub');
        $now = date('Y-m-d H:i:s');
        $due = $db->query(
            'SELECT r.*, t.name AS template_name FROM recurring_tickets r JOIN ticket_templates t ON t.id = r.template_id
             WHERE r.active = 1 AND r.next_run_at <= ? ORDER BY r.next_run_at, r.id',
            [$now],
        )->getResultArray();

        $out = [];

        foreach ($due as $r) {
            $tpl  = $db->table('ticket_templates')->where('id', (int) $r['template_id'])->get()->getRowArray();
            $next = self::nextRun($r);
            // Claim: only the run that moves next_run_at forward gets to create.
            $db->query('UPDATE recurring_tickets SET next_run_at = ?, last_run_at = ? WHERE id = ? AND next_run_at = ?', [$next, $now, (int) $r['id'], $r['next_run_at']]);
            if ($db->affectedRows() < 1) {
                continue;
            }
            if (! $tpl) {
                $out[] = 'Recurring #' . $r['id'] . ' skipped — template missing';

                continue;
            }
            $requester = $db->table('users')->where('id', (int) $r['requester_id'])->where('active', 1)->get()->getRowArray();
            if (! $requester) {
                $out[] = 'Recurring "' . $tpl['name'] . '" skipped — requester inactive';

                continue;
            }

            try {
                $t = (new self(null))->createFromTemplate($tpl, (int) $requester['id']);
                $db->table('ticket_messages')->insert([
                    'ticket_id' => $t['id'], 'kind' => 'system', 'user_id' => null,
                    'body'      => 'Raised automatically from template "' . $tpl['name'] . '" (recurring)', 'attachments' => '[]', 'created_at' => $now,
                ]);
                $out[] = 'Recurring "' . $tpl['name'] . '" raised ' . $t['code'] . ' (next ' . $next . ' UTC)';
            } catch (Throwable $e) {
                // Deliberately broad: one schedule that fails must not stop the others.
                log_message('error', 'Recurring ticket #{id} failed: {msg}', ['id' => $r['id'], 'msg' => $e->getMessage()]);
                $out[] = 'Recurring "' . $tpl['name'] . '" failed: ' . $e->getMessage();
            }
        }

        return $out;
    }

    // ---------- inbound email ----------

    /**
     * Normalise a Message-ID / In-Reply-To token: strip angle brackets and whitespace.
     */
    private static function cleanMessageId(?string $id): ?string
    {
        $id = trim((string) $id, " \t\r\n<>");

        return $id !== '' ? mb_substr($id, 0, 255) : null;
    }

    /**
     * Is this mail something a mail system generated rather than a person?
     * Bounces, out-of-office and vacation replies would otherwise open tickets
     * — and, since we mail the requester on creation, answer themselves forever.
     */
    private static function looksAutomated(string $from, string $subject, array $headers): ?string
    {
        $self = strtolower(trim(Settings::get('mail_from_email')));
        if ($self !== '' && $from === $self) {
            return 'sent from our own address';
        }

        return self::automatedReason($subject, $headers);
    }

    /**
     * Pure: the header/subject half of the auto-reply guard — why this mail
     * looks machine-sent (auto-reply, bulk, list…), or null.
     */
    public static function automatedReason(string $subject, array $headers): ?string
    {
        $h = [];

        foreach ($headers as $k => $v) {
            $h[strtolower(trim((string) $k))] = trim((string) $v);
        }
        if (isset($h['auto-submitted']) && strtolower($h['auto-submitted']) !== 'no') {
            return 'Auto-Submitted: ' . $h['auto-submitted'];
        }
        if (isset($h['x-auto-response-suppress'])) {
            return 'X-Auto-Response-Suppress present';
        }
        if (isset($h['precedence']) && in_array(strtolower($h['precedence']), ['bulk', 'auto_reply', 'junk', 'list'], true)) {
            return 'Precedence: ' . $h['precedence'];
        }
        $s = mb_strtolower(ltrim($subject));

        foreach (['automatic reply', 'out of office', 'autoreply', 'auto-reply', 'auto reply'] as $prefix) {
            if (str_starts_with($s, $prefix)) {
                return 'subject starts with "' . $prefix . '"';
            }
        }

        return null;
    }

    /**
     * Did the receiving mail system verify that this message really comes
     * from the address in its From header? The From header alone proves
     * nothing — anyone can type an agent's address into it — so staff
     * privileges by email (replying as the agent, #note, auto-assign) are only
     * granted when this is true.
     *
     * Accepted evidence, from the topmost Authentication-Results header (the
     * one our own receiving server added):
     *   - dmarc=pass, or compauth=pass (Exchange Online's composite verdict), or
     *   - dkim=pass with a signing domain (header.d) aligned to the From domain.
     * For mail polled through Graph, internal Microsoft 365 mail carries
     * "X-MS-Exchange-Organization-AuthAs: Internal" instead, which Exchange
     * strips from anything arriving from outside the organisation.
     * No evidence at all counts as unverified: fail closed.
     */
    /**
     * The Authentication-Results header to believe: the topmost of $values
     * whose authserv-id is $trustedServer. Anyone can write an
     * Authentication-Results header into the mail they send, so only one
     * stamped by the receiving server named in Admin counts (RFC 8601 §5).
     * Null when no server is named or it wrote none: intake then treats the
     * sender as unverified, and mail from staff addresses is not filed.
     *
     * @param list<string> $values in header order, topmost first
     */
    public static function trustedAuthenticationResults(array $values, string $trustedServer): ?string
    {
        $trusted = strtolower(trim($trustedServer));
        if ($trusted === '') {
            return null;
        }

        foreach ($values as $value) {
            if (strtolower(self::authservId($value)) === $trusted) {
                return $value;
            }
        }

        return null;
    }

    /**
     * The authserv-id an Authentication-Results header starts with (RFC 8601 §2.2).
     */
    public static function authservId(string $value): string
    {
        $value = ltrim((string) preg_replace('/^\s*(\([^()]*\)\s*)*/', '', $value));

        return preg_match('/^([^\s;()]+)/', $value, $m) ? $m[1] : '';
    }

    /**
     * Is there a receiving mail server whose verdict intake can read for mail
     * from this path? Graph always has Exchange's; IMAP and the webhook only
     * once Admin names the server (see trustedAuthenticationResults()).
     */
    public static function verificationConfigured(string $source): bool
    {
        return match ($source) {
            'graph' => true,
            'imap'  => trim(Settings::get('imap_trusted_authserv')) !== '',
            default => trim(Settings::get('inbound_trusted_authserv')) !== '',
        };
    }

    /**
     * Did the receiving mail server authenticate the From domain? See the
     * comment above trustedAuthenticationResults(). Every result must be
     * about the From domain itself: a dmarc=pass for the sender's *own*
     * domain (under a display name that looks like ours), or the text
     * "dmarc=pass" inside a comment or another property, proves nothing.
     */
    public static function senderAuthenticated(string $from, array $headers, string $source = ''): bool
    {
        $h = [];

        foreach ($headers as $k => $v) {
            $k = strtolower(trim((string) $k));
            if (! isset($h[$k])) {
                $h[$k] = strtolower(trim((string) $v));
            }
        }
        if ($source === 'graph' && ($h['x-ms-exchange-organization-authas'] ?? '') === 'internal') {
            return true;
        }
        $ar     = $h['authentication-results'] ?? '';
        $domain = strtolower((string) substr((string) strrchr($from, '@'), 1));
        if ($ar === '' || $domain === '') {
            return false;
        }
        $results = self::parseAuthenticationResults($ar);

        // DMARC evaluates the From domain, and says which one in header.from.
        $dmarcDomains = [];

        foreach ($results as $r) {
            if ($r['method'] === 'dmarc' && isset($r['props']['header.from'])) {
                $dmarcDomains[] = $r['props']['header.from'];
                if ($r['result'] === 'pass' && $r['props']['header.from'] === $domain) {
                    return true;
                }
            }
        }

        foreach ($results as $r) {
            // DKIM: a passing signature whose domain is aligned with From.
            if ($r['method'] === 'dkim' && $r['result'] === 'pass' && isset($r['props']['header.d'])) {
                $d = $r['props']['header.d'];
                if ($d !== '' && ($d === $domain || str_ends_with($domain, '.' . $d))) {
                    return true;
                }
            }
            // Exchange Online's composite verdict carries no domain of its own;
            // it is about the From header, so believe it only when the DMARC
            // result beside it names the same domain (or names none at all).
            if ($r['method'] === 'compauth' && $r['result'] === 'pass'
                && ($dmarcDomains === [] || in_array($domain, $dmarcDomains, true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * An Authentication-Results value (RFC 8601) as a list of results:
     * [['method' => 'dmarc', 'result' => 'pass', 'props' => ['header.from' => 'x.com']], ...].
     * Comments are dropped and quoted values unquoted first, so text inside
     * them (or inside another property, such as smtp.mailfrom=dmarc=pass@x)
     * can never pass for a result. Lower-cased throughout.
     *
     * @return list<array{method: string, result: string, props: array<string, string>}>
     */
    public static function parseAuthenticationResults(string $value): array
    {
        // 1. Drop (comments), nested or not, leaving "quoted strings" intact.
        $clean = '';
        $depth = 0;
        $inQ   = false;
        $len   = strlen($value);

        for ($i = 0; $i < $len; $i++) {
            $c = $value[$i];
            if ($c === '\\' && ($inQ || $depth > 0) && $i + 1 < $len) {
                if ($depth === 0) {
                    $clean .= $c . $value[$i + 1];
                }
                $i++;

                continue;
            }
            if ($depth === 0 && $c === '"') {
                $inQ = ! $inQ;
            } elseif (! $inQ && $c === '(') {
                $depth++;

                continue;
            } elseif (! $inQ && $c === ')' && $depth > 0) {
                $depth--;
                $clean .= ' ';

                continue;
            }
            if ($depth === 0) {
                $clean .= $c;
            }
        }

        // 2. Split into resinfo parts on ';' outside quotes, then into tokens.
        $parts = [];
        $buf   = '';
        $inQ   = false;
        $len   = strlen($clean);

        for ($i = 0; $i < $len; $i++) {
            $c = $clean[$i];
            if ($c === '\\' && $inQ && $i + 1 < $len) {
                $buf .= $clean[++$i];

                continue;
            }
            if ($c === '"') {
                $inQ = ! $inQ;
                $buf .= "\x00"; // marks a quote; never part of a value

                continue;
            }
            if ($c === ';' && ! $inQ) {
                $parts[] = $buf;
                $buf     = '';

                continue;
            }
            $buf .= ($inQ && ctype_space($c)) ? "\x01" : $c; // keep quoted spaces inside one token
        }
        $parts[] = $buf;

        $out = [];

        foreach ($parts as $n => $part) {
            $tokens = preg_split('/\s+/', trim(strtolower($part))) ?: [];
            $tokens = array_values(array_filter($tokens, static fn ($t) => $t !== ''));
            // The first part is the authserv-id (and an optional version), unless
            // the server skipped it and went straight to a result, as Exchange does.
            if ($n === 0 && ($tokens === [] || ! str_contains($tokens[0], '='))) {
                continue;
            }
            if ($tokens === [] || ! preg_match('#^([a-z0-9_\-]+)(?:/\d+)?=([a-z0-9_\-]+)$#', str_replace("\x00", '', $tokens[0]), $m)) {
                continue;
            }
            $props = [];

            foreach (array_slice($tokens, 1) as $tok) {
                $eq = strpos($tok, '=');
                if ($eq === false) {
                    continue;
                }
                $key = str_replace("\x00", '', substr($tok, 0, $eq));
                $val = str_replace(["\x00", "\x01"], ['', ' '], substr($tok, $eq + 1));
                // A local-part@domain value (header.i, smtp.mailfrom) keeps its
                // domain for comparisons; header.from and header.d are domains.
                if (in_array($key, ['header.from', 'header.d'], true) && str_contains($val, '@')) {
                    $val = substr((string) strrchr($val, '@'), 1);
                }
                if (! isset($props[$key])) {
                    $props[$key] = rtrim($val, '.');
                }
            }
            $out[] = ['method' => $m[1], 'result' => $m[2], 'props' => $props];
        }

        return $out;
    }

    /**
     * Find (or, per policy, create) the sender's user row.
     */
    private function senderUser(string $from, string $fromName): ?array
    {
        // Exact match only: under the column collation "devin@tickethüb.co"
        // would otherwise resolve to devin@tickethub.co and post as him.
        $user = Users::byEmail($from, true);
        if ($user) {
            return $user;
        }
        if (Users::emailTaken($from)) {
            log_message('warning', 'Inbound email from deactivated user {from} dropped.', ['from' => $from]);

            return null;
        }
        if (Settings::get('inbound_unknown_policy', 'create') !== 'create') {
            log_message('warning', 'Inbound email from unknown sender {from} dropped (inbound_unknown_policy=drop). Subject was not filed.', ['from' => $from]);

            return null;
        }
        $name = trim(preg_replace('/\s+/', ' ', $fromName));
        if ($name === '' || str_contains($name, '@')) {
            $name = ucwords(str_replace(['.', '_', '-'], ' ', explode('@', $from)[0]));
        }
        $now = date('Y-m-d H:i:s');

        try {
            $this->db->table('users')->insert([
                'name' => mb_substr($name, 0, 100), 'email' => mb_substr($from, 0, 150),
                // Unusable until reset: the account exists to own tickets, not to sign in.
                'password_hash'        => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                'role'                 => Role::Requester->value, 'active' => 1, 'color' => 'ink',
                'must_change_password' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        } catch (DatabaseException $e) {
            log_message('error', 'Could not auto-create requester {from}: {msg}', ['from' => $from, 'msg' => $e->getMessage()]);

            return null;
        }
        $user = $this->db->table('users')->where('id', $this->db->insertID())->get()->getRowArray();
        Audit::log('user.autocreated', $from . ' (inbound email)', null);
        log_message('info', 'Inbound email: created requester {name} <{from}>.', ['name' => $name, 'from' => $from]);

        return $user;
    }

    /**
     * Shared email intake for the webhook and the Graph poller.
     *
     * $attachments: either a list of {n,f,s} descriptors already on disk, or a
     * callable returning that list — the callable form is preferred because it
     * is only invoked once the sender has been accepted, so a dropped mail
     * writes nothing to disk.
     *
     * $meta: message_id, in_reply_to, references (string|list), headers
     * (name => value), from_name, and to / cc: the mail's other recipients
     * (a header value "A <a@x>, b@y" or a list of addresses). Those only
     * matter when the mail opens a NEW ticket: they become its Cc list
     * (TicketCc::forIntake). A reply never adds to an existing ticket's list.
     *
     * Returns ['ok' => bool, 'ticket' => code|null, 'action' => created|replied|skipped|ignored|duplicate, 'reason' => ...].
     */
    public function inboundEmail(string $from, string $subject, string $text, array|callable $attachments = [], array $meta = []): array
    {
        // The same RFC 5322 reading as IMAP (MimeMessage::parseAddress): a
        // quoted display name such as "<agent@company.com>" is a name, not the
        // sender, and a From with two addresses is refused as ambiguous.
        $parsed   = MimeMessage::parseAddress($from);
        $fromName = trim((string) ($meta['from_name'] ?? ''));
        $fromName = $fromName !== '' ? $fromName : $parsed['name'];
        $from     = $parsed['email'];
        if ($fromName !== '' && strpbrk($fromName, '@<>') !== false && strtolower($fromName) !== $from) {
            $fromName = ''; // a name dressed up as another address
        }
        $subject = trim($subject);
        $text    = self::fitBody(trim($text));
        $skip    = static fn (string $action, string $reason) => ['ok' => false, 'ticket' => null, 'action' => $action, 'reason' => $reason];

        if ($from === '') {
            return $skip('skipped', 'no single sender address in From');
        }
        if ($subject === '' && $text === '') {
            return $skip('skipped', 'empty message');
        }

        // Loop guard first: nothing about an auto-reply deserves a user lookup.
        if ($why = self::looksAutomated($from, $subject, (array) ($meta['headers'] ?? []))) {
            log_message('info', 'Inbound email from {from} ignored — {why}.', ['from' => $from, 'why' => $why]);

            return $skip('ignored', 'automated mail (' . $why . ')');
        }

        $messageId = self::cleanMessageId($meta['message_id'] ?? null);
        if ($messageId && $this->db->table('ticket_messages')->where('message_id', $messageId)->countAllResults()) {
            log_message('info', 'Inbound email {id} already ingested; skipping.', ['id' => $messageId]);

            return $skip('duplicate', 'already ingested (' . $messageId . ')');
        }

        // Did the receiving mail server vouch for the From domain? Only
        // meaningful once a trusted server is named for this intake path.
        $source    = (string) ($meta['source'] ?? '');
        $verified  = self::senderAuthenticated($from, (array) ($meta['headers'] ?? []), $source);
        $checkable = self::verificationConfigured($source);
        if ($checkable && ! $verified && Settings::get('inbound_unverified_policy', 'mark') === 'drop') {
            log_message('warning', 'Inbound email from {from} was not verified by the receiving mail server; dropped (inbound_unverified_policy=drop).', ['from' => $from]);
            Audit::log('inbound.unverified_sender_dropped', $from . ' — ' . mb_substr($subject, 0, 120));

            return $skip('skipped', 'unverified sender ' . $from);
        }

        $user = $this->senderUser($from, $fromName);
        if (! $user) {
            return $skip('skipped', 'unknown or inactive sender ' . $from);
        }
        $isAgent = Role::isStaff($user['role']);
        $now     = date('Y-m-d H:i:s');
        // Staff powers by email need proof the mail really came from them.
        // An unverified message "from" an agent is not filed at all — neither
        // as the agent (that is the spoof) nor as a new ticket in their name.
        if ($isAgent && ! $verified) {
            log_message('warning', 'Inbound email claiming to be from staff member {from} was not verified by the receiving mail server (no DMARC/DKIM pass); dropped.', ['from' => $from]);
            Audit::log('inbound.unverified_staff_sender', $from . ' — ' . mb_substr($subject, 0, 120), (int) $user['id']);

            return $skip('skipped', 'unverified staff sender ' . $from);
        }

        // ---- threading: code in the subject, else In-Reply-To / References ----
        $t = null;
        if (preg_match('/\b((?:INC|SR)-\d{3,6})\b/i', $subject, $m)) {
            $t = $this->db->table('tickets')->where('code', strtoupper($m[1]))->get()->getRowArray();
        }
        if (! $t) {
            $refs = [];

            foreach ([(array) ($meta['in_reply_to'] ?? []), (array) ($meta['references'] ?? [])] as $list) {
                foreach ($list as $raw) {
                    foreach (preg_split('/\s+/', trim((string) $raw)) ?: [] as $token) {
                        if ($id = self::cleanMessageId($token)) {
                            $refs[] = $id;
                        }
                    }
                }
            }
            if ($refs) {
                $hit = $this->db->table('ticket_messages')->select('ticket_id')->whereIn('message_id', array_unique($refs))
                    ->orderBy('id', 'DESC')->get()->getRowArray();
                if ($hit) {
                    $t = $this->db->table('tickets')->where('id', (int) $hit['ticket_id'])->get()->getRowArray();
                }
            }
        }
        // Only the requester, a watcher, an address on the ticket's Cc list or an
        // agent may append to a ticket by referencing it — codes are sequential,
        // so anyone could otherwise guess one. A colleague in an organization
        // that shares tickets may too, but only while it is open: reopening
        // someone else's ticket is not theirs to do.
        $viaCc = false;
        if ($t && ! $isAgent && (int) $t['requester_id'] !== (int) $user['id']
            && ! in_array((int) $user['id'], self::watcherIds((int) $t['id']), true)
            && ! (th_is_open($t) && TicketAccess::requesterCanSee($user, $t))) {
            $viaCc = TicketCc::has((int) $t['id'], $from);
            if (! $viaCc) {
                log_message('info', 'Inbound email referenced {code} from a non-participant; filing a new ticket instead.', ['code' => $t['code']]);
                $t = null;
            }
        }
        if ($viaCc) {
            // The address now has an account (found, or created per the unknown-sender policy).
            try {
                $this->db->table('ticket_cc')->where('ticket_id', (int) $t['id'])->where('email', $from)
                    ->where('user_id', null)->update(['user_id' => (int) $user['id']]);
            } catch (DatabaseException) {
                // only a convenience link
            }
        }

        // ---- reopen window: an old closed ticket gets a fresh one, linked back ----
        $followUpOf = null;
        if ($t && ! th_is_open($t)) {
            $days   = max(0, (int) Settings::get('inbound_reopen_days', '5'));
            $closed = strtotime($t['resolved_at'] ?: $t['updated_at']);
            // A rejected request is never reopened by mail either — the reply
            // becomes a new ticket, linked back, like one outside the window.
            if (($closed && (time() - $closed) > $days * 86400) || self::requestRejected((int) $t['id'])) {
                $followUpOf = $t;
                $t          = null;
            }
        }

        // Sender accepted and destination known: only now touch the disk.
        $atts = is_callable($attachments) ? (array) $attachments() : $attachments;
        // Files the callable (or the caller, before us) refused: said on the ticket below.
        $refusedNote = self::refusedAttachmentsNote(self::takeRefusedAttachments());
        // Agents see when the receiving mail server could not vouch for the
        // sender: the From address alone is not proof of who wrote it.
        $noteUnverified = function (int $ticketId) use ($checkable, $verified, $from, $now): void {
            if ($checkable && ! $verified) {
                $this->db->table('ticket_messages')->insert([
                    'ticket_id'   => $ticketId, 'kind' => 'system', 'user_id' => null,
                    'body'        => 'Sender not verified: the receiving mail server did not confirm that this email came from ' . $from . ' (no DMARC or aligned DKIM pass). Check before acting on it.',
                    'attachments' => '[]', 'created_at' => $now,
                ]);
            }
        };
        $noteRefused = function (int $ticketId) use ($refusedNote, $now): void {
            if ($refusedNote !== '') {
                $this->db->table('ticket_messages')->insert([
                    'ticket_id' => $ticketId, 'kind' => 'system', 'user_id' => null,
                    'body'      => $refusedNote, 'attachments' => '[]', 'created_at' => $now,
                ]);
            }
        };

        if ($t) {
            // A reply from a mail client quotes the whole conversation below it,
            // which the ticket already shows: keep only what is new.
            $text = self::replyText($text, $subject);
            // An agent's first line of "#note" files it as a private note
            // rather than a reply the requester sees.
            $kind = 'reply';
            if ($isAgent) {
                if (preg_match('/^\s*#note\b[ \t]*\r?\n?/i', $text)) {
                    $kind = 'note';
                    $text = trim((string) preg_replace('/^\s*#note\b[ \t]*\r?\n?/i', '', $text, 1));
                }
                // Same scope rule as the workspace: quoting a code in a subject
                // is not a way into another team's tickets.
                if (! self::agentCanSee($user, $t) && ! in_array((int) $user['id'], self::watcherIds((int) $t['id']), true)) {
                    log_message('warning', 'Inbound email: {who} replied to {code} outside their group scope; dropped.', ['who' => $user['email'], 'code' => $t['code']]);

                    return $skip('skipped', 'staff reply outside group scope (' . $t['code'] . ')');
                }
            }
            $row = [
                'ticket_id'   => $t['id'], 'kind' => $kind, 'user_id' => $user['id'],
                'body'        => $text !== '' ? $text : $subject,
                'attachments' => json_encode($atts), 'created_at' => $now,
            ];
            if ($messageId) {
                $row['message_id'] = $messageId;
            }
            $this->db->table('ticket_messages')->insert($row);
            $noteRefused((int) $t['id']);
            $noteUnverified((int) $t['id']);
            $upd = ['updated_at' => $now];
            $to  = $t['status'];
            if ($kind === 'reply') {
                // The requester answering a Pending ticket resumes it; any reply
                // reopens a finished one (inside the window, checked above); a
                // staff reply takes a new ticket to Open.
                if (($t['status'] === TicketStatus::Pending->value && ! $isAgent) || ! th_is_open($t) || ($isAgent && $t['status'] === TicketStatus::New->value)) {
                    $to = TicketStatus::Open->value;
                }
                if ($isAgent) {
                    $upd += TicketTransitions::firstResponse($t, $now);
                }
                // Only an agent whose scope covers the ticket takes it: a watcher
                // from another team may reply, but is not made its owner.
                if ($isAgent && empty($t['agent_id']) && self::agentCanSee($user, $t)) {
                    $upd['agent_id'] = (int) $user['id'];
                }
            }
            $move = (new TicketTransitions())->change($t, $to, null, [
                'set'    => $upd, 'now' => $now, 'guard' => false,
                'note'   => $to === TicketStatus::Open->value && ! th_is_open($t) ? 'Reopened by an email reply from ' . $user['name'] : false,
                'notify' => false, 'automations' => false,
            ]);
            if (! empty($upd['agent_id'])) {
                $this->db->table('ticket_messages')->insert([
                    'ticket_id' => $t['id'], 'kind' => 'system', 'user_id' => null,
                    'body'      => 'Assigned to ' . $user['name'], 'attachments' => '[]', 'created_at' => $now,
                ]);
            }
            $fresh = $move['ticket'];
            if ($kind === 'reply') {
                // The same promise the reply box makes: the requester is emailed
                // when someone else (an agent, a watcher or a colleague) replies.
                if ($isAgent || (int) $user['id'] !== (int) $t['requester_id']) {
                    try {
                        service('mailer')->sendTemplate('Public reply sent', $fresh, $this->userById((int) $t['requester_id']) ?? [], $user, ['message' => $row['body']]);
                    } catch (Throwable $e) {
                        // Deliberately broad: the reply is stored; a mail failure must not lose it.
                        log_message('error', 'Reply-by-email notify failed: {msg}', ['msg' => $e->getMessage()]);
                    }
                }
                self::notifyReply($fresh, (int) $user['id'], $user['name']);
            }

            // Never fatal (see fireUpdated()).
            TicketTransitions::fireUpdated((int) $t['id']);

            return ['ok' => true, 'ticket' => $t['code'], 'action' => $kind === 'note' ? 'noted' : 'replied', 'reason' => ''];
        }

        $body = $text !== '' ? $text : '(no body)';
        if ($followUpOf) {
            // The quoted part is the old ticket's conversation, which is linked.
            $body = self::replyText($text, $subject);
            $body = $body !== '' ? $body : '(no body)';
            $body = 'Follow-up to ' . $followUpOf['code'] . ' (closed ' . th_rel($followUpOf['resolved_at'] ?: $followUpOf['updated_at']) . ").\n\n" . $body;
        }
        // Cc list: a fresh mail copies its other To/Cc recipients; a follow-up
        // to an old ticket (it is a reply) keeps that ticket's list rather than
        // whoever this reply happened to copy.
        // Mail the server could not verify copies no one: otherwise a forged
        // From with the forger on Cc would send them every agent reply.
        if ($followUpOf) {
            $cc = TicketCc::emails((int) $followUpOf['id']);
        } elseif (! $verified) {
            $cc = [];
        } else {
            $headers = (array) ($meta['headers'] ?? []);
            $cc      = TicketCc::forIntake(
                array_merge(TicketCc::parseList($meta['to'] ?? null), TicketCc::parseList($meta['cc'] ?? null)),
                (string) $user['email'],
                self::automatedReason($subject, $headers) !== null,
            );
        }
        $t = $this->create([
            'subject'      => $subject !== '' ? mb_substr($subject, 0, 250) : 'Email from ' . $user['name'],
            'body'         => $body,
            'requester_id' => $followUpOf ? (int) $followUpOf['requester_id'] : (int) $user['id'],
            'type'         => $followUpOf['type'] ?? 'Incident', 'source' => 'Email',
            'category'     => $followUpOf['category'] ?? TicketValues::defaultCategory(),
            'group_id'     => $followUpOf ? (int) $followUpOf['group_id'] : null,
            'attachments'  => $atts,
            'message_id'   => $messageId,
            'cc'           => $cc,
        ]);
        $noteRefused((int) $t['id']);
        $noteUnverified((int) $t['id']);
        if ($followUpOf) {
            try {
                $this->db->table('ticket_links')->insert([
                    'from_id'    => (int) $t['id'], 'to_id' => (int) $followUpOf['id'], 'kind' => 'related',
                    'created_by' => null, 'created_at' => $now,
                ]);
            } catch (DatabaseException) {
                // already linked — harmless
            }
            $this->db->table('ticket_messages')->insert([
                'ticket_id' => $t['id'], 'kind' => 'system', 'user_id' => null,
                'body'      => 'Opened from an email reply to ' . $followUpOf['code'] . ', which was closed more than '
                    . Settings::get('inbound_reopen_days', '5') . ' days ago',
                'attachments' => '[]', 'created_at' => $now,
            ]);
        }

        return ['ok' => true, 'ticket' => $t['code'], 'action' => 'created', 'reason' => ''];
    }
}
