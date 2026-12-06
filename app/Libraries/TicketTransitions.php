<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Enums\TicketStatus;
use App\Models\TicketModel;
use CodeIgniter\Database\BaseConnection;
use InvalidArgumentException;
use Throwable;

/**
 * The one way a ticket's status changes.
 *
 * Every path that moves a ticket — the ticket page (status menu, Resolve,
 * Reopen, "resolve on send"), bulk edit, approvals, the portal and the API,
 * email replies, catalog requests and automation rules — calls change(), so
 * the side effects are applied the same way everywhere:
 *
 *  - resolved_at follows the status: set when resolving, kept when closing a
 *    resolved ticket (closing is not a second resolution), set when closing
 *    straight from an open state, cleared on going back to an open state;
 *  - the reopen counter and the SLA stop-the-clock accounting (entering
 *    Pending opens a pause; leaving it banks the waited working time and
 *    pushes the targets out), via th_status_change();
 *  - the guards: a request still awaiting approval cannot be resolved or
 *    closed, and a rejected request cannot be reopened (refusal());
 *  - the history row (a system note), the "Status → Resolved" notification
 *    (which also mints the CSAT link) and the "Ticket is updated" automations,
 *    which in turn send the outbound webhooks.
 *
 * Moving a ticket to the status it already has changes nothing: no timestamp
 * moves, no note, no email.
 *
 * What differs per path is passed in $context, so each keeps its own wording
 * and timing (see change()). The caller still owns its transaction and row
 * lock; with 'defer' the notifications and automations are handed back to be
 * run once the transaction has committed (finish()).
 */
final class TicketTransitions
{
    public const OK                = 'ok';
    public const UNCHANGED         = 'unchanged';
    public const INVALID           = 'invalid';
    public const AWAITING_APPROVAL = 'awaiting_approval';
    public const REJECTED_REQUEST  = 'rejected_request';

    /**
     * Statuses that finish a ticket.
     */
    public const FINISHED = TicketStatus::FINISHED_STATES;

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
        helper('tickethub');
    }

    // ---------- rules (no writes) ----------

    /**
     * Why $ticket may not move to $to, or null when it may: INVALID,
     * AWAITING_APPROVAL or REJECTED_REQUEST.
     */
    public static function refusal(array $ticket, string $to): ?string
    {
        helper('tickethub');
        if (! isset(TH_STATUS[$to])) {
            return self::INVALID;
        }
        if (self::approvalBlocks((int) ($ticket['id'] ?? 0), $to)) {
            return self::AWAITING_APPROVAL;
        }
        if (self::rejectedBlocks($ticket, $to)) {
            return self::REJECTED_REQUEST;
        }

        return null;
    }

    /**
     * A service request waiting on an approval cannot be resolved or closed
     * by anyone (not even a supervisor, nor a rule) until the approval is
     * decided; otherwise the decision would never be recorded.
     */
    public static function approvalBlocks(int $ticketId, string $to): bool
    {
        if (! in_array($to, self::FINISHED, true)) {
            return false;
        }

        return db_connect()->table('ticket_approvals')
            ->where('ticket_id', $ticketId)->where('status', 'Pending')->countAllResults() > 0;
    }

    /**
     * Moving a finished ticket back to an open status is refused when it is a
     * rejected service request: reopen + resolve would fulfil it with no
     * approval. Raising a new request is the way forward.
     */
    public static function rejectedBlocks(array $ticket, string $to): bool
    {
        helper('tickethub');

        return ! th_is_open($ticket)
            && ! in_array($to, self::FINISHED, true)
            && TicketIntake::requestRejected((int) ($ticket['id'] ?? 0));
    }

    /**
     * The columns a move to $to writes (status, resolved_at, reopen_count,
     * pause accounting); empty when the ticket already has that status.
     */
    public static function columns(array $ticket, string $to, ?string $now = null): array
    {
        helper('tickethub');
        if ($to === ($ticket['status'] ?? null)) {
            return [];
        }
        $now ??= date('Y-m-d H:i:s');

        return th_status_change($ticket, ['status' => $to] + self::resolvedAt($ticket, $to, $now));
    }

    /**
     * resolved_at for a move to $to: set when resolving, kept when closing a
     * resolved ticket, set when closing straight from open (that is the
     * resolution), cleared on going back to an open state.
     */
    public static function resolvedAt(array $ticket, string $to, string $now): array
    {
        helper('tickethub');
        if ($to === TicketStatus::Resolved->value) {
            return ['resolved_at' => $now];
        }
        if (in_array($to, TH_OPEN_STATES, true)) {
            return ['resolved_at' => null];
        }
        if ($to === TicketStatus::Closed->value && empty($ticket['resolved_at'])) {
            return ['resolved_at' => $now];
        }

        return [];
    }

    /**
     * The first-response timestamp a public reply by staff sets, when the
     * ticket has none yet.
     */
    public static function firstResponse(array $ticket, string $now): array
    {
        return empty($ticket['responded_at']) ? ['responded_at' => $now] : [];
    }

    // ---------- applying a change ----------

    /**
     * Move $ticket to $to on behalf of $actorId (null: the system).
     *
     * $context:
     *  - set (array)          other columns to write in the same UPDATE (an
     *                         assignee, responded_at, recomputed targets…);
     *                         they win over the status columns. updated_at is
     *                         always written. The row goes through
     *                         App\Models\TicketModel's rules first: values
     *                         they refuse throw InvalidArgumentException
     *                         before anything is written.
     *  - note (string|false)  the system note to write; default "Status
     *                         changed to {status}" when the status changed,
     *                         false for none. An explicit text is written
     *                         whenever anything was written.
     *  - note_by (?int)       user on the note; default $actorId.
     *  - note_columns (array) extra ticket_messages columns for the note
     *                         (approval_id).
     *  - guard (bool)         check refusal() first; default true.
     *  - notify (bool|array)  true (default): "Status → Resolved" when the
     *                         ticket is resolved; [trigger, extra]: that
     *                         template instead; false: nothing.
     *  - automations (bool)   fire "Ticket is updated" rules (and with them
     *                         the webhooks); default true.
     *  - defer (bool)         hand the notification and automations back in
     *                         'after' instead of running them; run them with
     *                         finish() once the caller's transaction is done.
     *  - now (string)         the timestamp to use.
     *
     * Returns result (OK, UNCHANGED or a refusal() reason), changed (did the
     * status move), ticket (the row after the change), update (the columns
     * written) and after (deferred work, see finish()).
     *
     * @return array{result: string, changed: bool, ticket: array, update: array, after: list<callable>}
     *
     * @throws InvalidArgumentException when TicketModel refuses the values (nothing is written)
     */
    public function change(array $ticket, string $to, ?int $actorId, array $context = []): array
    {
        $out = ['result' => self::OK, 'changed' => false, 'ticket' => $ticket, 'update' => [], 'after' => []];
        if (! isset(TH_STATUS[$to])) {
            return ['result' => self::INVALID] + $out;
        }
        if (($context['guard'] ?? true) && ($why = self::refusal($ticket, $to)) !== null) {
            return ['result' => $why] + $out;
        }

        $now    = $context['now'] ?? date('Y-m-d H:i:s');
        $status = self::columns($ticket, $to, $now);
        $set    = $context['set'] ?? [];
        unset($set['status']);
        if ($status === [] && $set === []) {
            return ['result' => self::UNCHANGED] + $out;
        }
        $upd = array_merge($status, $set);
        $upd += ['updated_at' => $now];
        $changed = $status !== [];

        // Checked before the transaction opens, so a refusal leaves nothing half-done.
        $tickets = new TicketModel();
        $tickets->assertValid($upd);

        $this->db->transStart();
        $tickets->update((int) $ticket['id'], $upd);

        $note = $context['note'] ?? null;
        if ($note === null && $changed) {
            $note = 'Status changed to ' . $to;
        }
        if (is_string($note) && $note !== '') {
            $this->writeNote(
                (int) $ticket['id'],
                $note,
                array_key_exists('note_by', $context) ? $context['note_by'] : $actorId,
                $now,
                (array) ($context['note_columns'] ?? []),
            );
        }
        $this->db->transComplete();

        $fresh = array_merge($ticket, $upd);
        $after = [];

        $notify = $context['notify'] ?? true;
        if ($notify === true && $changed && $to === TicketStatus::Resolved->value) {
            $notify = ['Status → Resolved', []];
        }
        if (is_array($notify)) {
            [$trigger, $extra] = $notify + [1 => []];
            $after[]           = fn () => $this->notify((string) $trigger, $fresh, (array) $extra);
        }
        if ($context['automations'] ?? true) {
            $after[] = static fn () => self::fireUpdated((int) $ticket['id']);
        }

        $out = ['changed' => $changed, 'ticket' => $fresh, 'update' => $upd, 'after' => $after] + $out;
        if (! ($context['defer'] ?? false)) {
            self::finish($out);
            $out['after'] = [];
        }

        return $out;
    }

    /**
     * Run what a deferred change() handed back: its notification and automations.
     */
    public static function finish(array $result): void
    {
        foreach ($result['after'] ?? [] as $fn) {
            $fn();
        }
    }

    /**
     * Fire "Ticket is updated" automations (and the webhooks after them); never fatal.
     */
    public static function fireUpdated(int $ticketId): void
    {
        try {
            (new AutomationEngine())->event('Ticket is updated', $ticketId);
        } catch (Throwable $e) {
            // Deliberately broad: automations and webhooks must not break the action that fired them.
            log_message('error', 'Automation event failed: {msg}', ['msg' => $e->getMessage()]);
        }
    }

    private function writeNote(int $ticketId, string $body, ?int $userId, string $now, array $columns): void
    {
        $this->db->table('ticket_messages')->insert([
            'ticket_id' => $ticketId, 'kind' => 'system', 'user_id' => $userId,
            'body'      => $body, 'attachments' => '[]', 'created_at' => $now,
        ] + $columns);
    }

    /**
     * A notification template for the ticket's requester (and assignee,
     * watchers, Cc, as the template says); never throws.
     */
    private function notify(string $trigger, array $ticket, array $extra): void
    {
        try {
            $users     = $this->db->table('users');
            $requester = $users->where('id', (int) $ticket['requester_id'])->get()->getRowArray() ?? [];
            $agent     = ! empty($ticket['agent_id'])
                ? $this->db->table('users')->where('id', (int) $ticket['agent_id'])->get()->getRowArray()
                : null;
            service('mailer')->sendTemplate($trigger, $ticket, $requester, $agent, $extra);
        } catch (Throwable $e) {
            // Deliberately broad: a mail failure must never undo the change it reports.
            log_message('error', 'notify({trigger}) failed: {msg}', ['trigger' => $trigger, 'msg' => $e->getMessage()]);
        }
    }
}
