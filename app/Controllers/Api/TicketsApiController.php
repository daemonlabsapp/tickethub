<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Enums\Role;
use App\Enums\TicketStatus;
use App\Libraries\Audit;
use App\Libraries\TicketAccess;
use App\Libraries\TicketCc;
use App\Libraries\TicketIntake;
use App\Libraries\TicketTransitions;
use App\Libraries\TicketValues;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * JSON API for tickets.
 *
 * Deliberately thin: it reuses the same intake, scoping and notification paths
 * the UI uses, so an API-created ticket is routed, SLA'd and notified exactly
 * like one raised at the desk. Anything else would drift.
 *
 * Auth is a bearer token bound to a user (see App\Filters\ApiAuth), so every
 * response is already limited to what that person may see.
 */
class TicketsApiController extends ApiController
{
    /**
     * GET api/tickets — filtered and paged in SQL, newest first. Filters:
     * status, priority, type, category (exact, letter case included), open=1,
     * group_id, agent_id, requester_id, q (subject or code, any letter case).
     * Paging: page (from 1) and per_page (1-100, default 25).
     */
    public function index(): ResponseInterface
    {
        $get = fn (string $k): string => is_string($v = $this->request->getGet($k)) ? $v : '';
        $b   = TicketAccess::visibleScope($this->db->table('tickets'), $this->me);

        // Exact, as these filters always were: "resolved" is not "Resolved",
        // which the case-insensitive collation alone would let through.
        foreach (['status', 'priority', 'type', 'category'] as $f) {
            if (($v = $get($f)) !== '') {
                $b->where('BINARY ' . $f . ' = ' . $this->db->escape($v), null, false);
            }
        }
        if ($get('open') === '1') {
            $b->whereIn('status', TH_OPEN_STATES);
        }

        foreach (['group_id', 'agent_id', 'requester_id'] as $f) {
            if ($id = (int) $get($f)) {
                $b->where($f, $id);
            }
        }
        // Subject or code, any letter case but otherwise literal (an accent
        // counts; % and _ are plain characters).
        $q = mb_strtolower(trim($get('q')));
        if ($q !== '') {
            $like = $this->db->escape('%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%');
            $b->where("LOWER(CONCAT(subject, ' ', code)) COLLATE utf8mb4_bin LIKE {$like} ESCAPE '!'", null, false);
        }

        [$page, $perPage] = $this->paging();
        $total            = (int) $b->countAllResults(false);
        $rows             = $b->orderBy('id', 'DESC')->limit($perPage, ($page - 1) * $perPage)->get()->getResultArray();

        return $this->ok([
            'data' => array_map([$this, 'shape'], $rows),
            'page' => $page, 'per_page' => $perPage, 'total' => $total,
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage],
        ]);
    }

    public function show(string $code): ResponseInterface
    {
        $t = $this->ticketScoped($code);
        if (! $t) {
            return $this->fail('Ticket not found', 404);
        }

        return $this->ok($this->shape($t) + ['messages' => $this->messageList((int) $t['id'])]);
    }

    /**
     * GET api/tickets/{code}/messages — the conversation only.
     */
    public function messages(string $code): ResponseInterface
    {
        $t = $this->ticketScoped($code);
        if (! $t) {
            return $this->fail('Ticket not found', 404);
        }
        $all              = $this->messageList((int) $t['id']);
        [$page, $perPage] = $this->paging();

        return $this->ok([
            'data' => array_slice($all, ($page - 1) * $perPage, $perPage),
            'page' => $page, 'per_page' => $perPage, 'total' => count($all),
        ]);
    }

    public function create(): ResponseInterface
    {
        $in = $this->json();
        if ($in === null) {
            return $this->fail('Invalid JSON body', 400);
        }
        if (empty($in['subject']) || empty($in['body'])) {
            return $this->fail('subject and body are required', 422);
        }
        if (! is_string($in['body']) || TicketIntake::bodyTooLong($in['body'])) {
            return $this->fail('body must be a string of at most ' . TicketIntake::BODY_MAX_BYTES . ' bytes', 422);
        }

        $requesterId = (int) ($in['requester_id'] ?? 0);
        if ($requesterId && ! $this->db->table('users')->where('id', $requesterId)->where('active', 1)->countAllResults()) {
            return $this->fail('requester_id does not match an active user', 422);
        }
        if ($requesterId && ! $this->isAgent() && $requesterId !== (int) $this->me['id']) {
            return $this->fail('You can only raise tickets as yourself', 403);
        }

        $groupId = isset($in['group_id']) && $in['group_id'] !== '' ? (int) $in['group_id'] : null;
        if ($groupId !== null && ! $this->db->table('groups')->where('id', $groupId)->countAllResults()) {
            return $this->fail('group_id does not match a group', 422);
        }
        // Same rule as the New ticket form: an agent may only file into a
        // group they can use; leave it empty to let routing decide.
        if ($groupId !== null && ! $this->canUseGroup($groupId)) {
            return $this->fail('You cannot file a ticket into that group', 403);
        }

        // A value off the list is an error, not a silent default; omitted
        // fields still get Medium / Incident / Software. The source is always API.
        [$values, $badField] = TicketValues::resolve($in, ['priority', 'type', 'category']);
        if ($badField !== null) {
            return $this->fail(TicketValues::message($badField), 422);
        }

        // Cc list: agents only; every address checked, one bad one refuses the call.
        $cc = [];
        if (array_key_exists('cc', $in) && $in['cc'] !== null && $in['cc'] !== []) {
            if (! $this->isAgent()) {
                return $this->fail('Only agents can copy people on a ticket', 403);
            }
            [$ccError, $cc] = TicketCc::check(['requester_id' => $requesterId ?: (int) $this->me['id']], $in['cc']);
            if ($ccError !== null) {
                return $this->fail($ccError, 422);
            }
        }

        $t = $this->createTicket([
            'subject' => mb_substr((string) $in['subject'], 0, 250),
            'body'    => (string) $in['body'],
            // Defaults to the token's own user, which makes the common
            // "raise a ticket as me" call a two-field request.
            'requester_id' => $requesterId ?: (int) $this->me['id'],
            'priority'     => $values['priority'],
            'type'         => $values['type'],
            'category'     => $values['category'],
            'source'       => 'API',
            'group_id'     => $groupId,
            'cc'           => $cc,
        ]);

        Audit::log('api.ticket_created', $t['code']);

        // Re-read so the response is the canonical row — createTicket() hands back
        // the insert payload, which has no resolved_at and no routing side effects.
        $fresh = $this->ticketByCode($t['code']) ?? $t;

        return $this->ok($this->shape($fresh), 201);
    }

    /**
     * PATCH api/tickets/{code} — status, priority, type, category, subject,
     * agent_id, group_id, tags, cc (replaces the whole Cc list; [] clears it).
     * Same authorisation as the ticket page:
     * canAssignTo() / canUseGroup() decide who may hand work where.
     */
    public function update(string $code): ResponseInterface
    {
        $t = $this->ticketScoped($code);
        if (! $t) {
            return $this->fail('Ticket not found', 404);
        }
        if (! $this->isAgent()) {
            return $this->fail('Only agents can change tickets', 403);
        }
        $in = $this->json();
        if ($in === null) {
            return $this->fail('Invalid JSON body', 400);
        }
        $allowedKeys = ['status', 'priority', 'type', 'category', 'subject', 'agent_id', 'group_id', 'tags', 'cc'];
        $changes     = array_intersect_key($in, array_flip($allowedKeys));
        if (! $changes) {
            return $this->fail('Nothing to change — send one of: ' . implode(', ', $allowedKeys), 422);
        }

        $now      = date('Y-m-d H:i:s');
        $upd      = ['updated_at' => $now];
        $notes    = [];
        $after    = [];
        $statusTo = null;
        $move     = [];

        foreach ($changes as $field => $value) {
            switch ($field) {
                case 'status':
                    if (! is_string($value) || ! in_array($value, TicketValues::allowed('status'), true)) {
                        return $this->fail(TicketValues::message('status'), 422);
                    }
                    if ($value !== $t['status']) {
                        $why = TicketTransitions::refusal($t, $value);
                        if ($why === TicketTransitions::AWAITING_APPROVAL) {
                            return $this->fail('This request is still waiting on an approval; approve or reject it first', 409);
                        }
                        if ($why === TicketTransitions::REJECTED_REQUEST) {
                            return $this->fail('This request was rejected, so it stays closed; raise a new request instead', 409);
                        }
                        // Applied with the rest below; its "Status → Resolved" goes
                        // out in this place among the other notifications.
                        $statusTo = $value;
                        $notes[]  = 'Status changed to ' . $value;
                        $after[]  = static function () use (&$move) {
                            TicketTransitions::finish($move);
                        };
                    }
                    break;

                case 'priority':
                case 'type':
                case 'category':
                    // A category may also stay what it is (perhaps since deactivated).
                    $allowed = TicketValues::allowedFor($field, $t);
                    if (! in_array($value, $allowed, true)) {
                        return $this->fail($field . ' must be one of ' . implode(', ', $allowed), 422);
                    }
                    if ($value !== $t[$field]) {
                        $upd[$field] = $value;
                        $notes[]     = ucfirst($field) . ' set to ' . $value;
                    }
                    break;

                case 'subject':
                    $value = trim((string) $value);
                    if ($value === '') {
                        return $this->fail('subject cannot be empty', 422);
                    }
                    $upd['subject'] = mb_substr($value, 0, 250);
                    $notes[]        = 'Subject edited';
                    break;

                case 'agent_id':
                    $agentId = $value === null || $value === '' ? null : (int) $value;
                    if ($agentId && ! $this->db->table('users')->where('id', $agentId)->where('active', 1)->whereIn('role', Role::STAFF)->countAllResults()) {
                        return $this->fail('agent_id does not match an active agent', 422);
                    }
                    if (! $this->canAssignTo($agentId)) {
                        return $this->fail('You cannot assign this ticket to that person', 403);
                    }
                    if ($agentId !== ((int) $t['agent_id'] ?: null)) {
                        $upd['agent_id'] = $agentId;
                        $notes[]         = $agentId ? 'Assigned to ' . ($this->userById($agentId)['name'] ?? '?') : 'Unassigned';
                        if ($agentId && $agentId !== (int) $this->me['id']) {
                            $after[] = function () use ($t, &$upd, $agentId) {
                                $fresh = array_merge($t, $upd);
                                $this->notify('Ticket assigned', $fresh);
                                $this->notifyUsers([$agentId], 'assigned', $t['code'] . ' assigned to you by ' . $this->me['name'], site_url('app/tickets/' . $t['code']), (int) $t['id'], $t['subject']);
                            };
                        }
                    }
                    break;

                case 'group_id':
                    $groupId = (int) $value;
                    if (! $this->canUseGroup($groupId, $t)) {
                        return $this->fail($this->db->table('groups')->where('id', $groupId)->countAllResults()
                            ? 'You cannot move this ticket into that group' : 'group_id does not match a group', $this->db->table('groups')->where('id', $groupId)->countAllResults() ? 403 : 422);
                    }
                    if ($groupId !== (int) $t['group_id']) {
                        $upd['group_id'] = $groupId;
                        $g               = $this->db->table('groups')->where('id', $groupId)->get()->getRowArray();
                        $notes[]         = 'Moved to ' . ($g['name'] ?? '?');
                    }
                    break;

                case 'tags':
                    if (is_string($value)) {
                        $value = preg_split('/[,\s]+/', $value, -1, PREG_SPLIT_NO_EMPTY);
                    }
                    if (! is_array($value)) {
                        return $this->fail('tags must be an array of strings', 422);
                    }
                    $tags = [];

                    foreach ($value as $tag) {
                        $tag = strtolower(preg_replace('/\s+/', '-', trim((string) $tag)));
                        if ($tag !== '' && mb_strlen($tag) <= 30 && ! in_array($tag, $tags, true)) {
                            $tags[] = $tag;
                        }
                    }
                    $upd['tags'] = json_encode(array_slice($tags, 0, 20));
                    $notes[]     = 'Tags set to ' . ($tags ? implode(', ', $tags) : 'none');
                    break;

                case 'cc':
                    // Checked here, written below with the rest: a bad address changes nothing.
                    [$ccError, $ccWanted] = TicketCc::check($t, $value === null ? [] : $value);
                    if ($ccError !== null) {
                        return $this->fail($ccError, 422);
                    }
                    break;
            }
        }

        if (isset($ccWanted)) {
            $r = TicketCc::replace($t, $ccWanted, (int) $this->me['id']);
            if ($r['added']) {
                $notes[] = implode(', ', $r['added']) . ' added to Cc by ' . $this->me['name'];
            }
            if ($r['removed']) {
                $notes[] = implode(', ', $r['removed']) . ' removed from Cc by ' . $this->me['name'];
            }
        }

        if ($statusTo !== null || count($upd) > 1 || $notes) {
            // The status note is among $notes (written in field order below).
            $move = (new TicketTransitions())->change($t, $statusTo ?? $t['status'], (int) $this->me['id'], [
                'set'   => $upd, 'now' => $now, 'guard' => false, 'note' => false,
                'defer' => true, 'automations' => false,
            ]);

            foreach ($notes as $n) {
                $this->addSystemNote((int) $t['id'], $n);
            }

            foreach ($after as $fn) {
                $fn();
            }
            $this->fireUpdated((int) $t['id']);
            Audit::log('api.ticket_updated', $t['code'] . ' — ' . implode('; ', $notes));
        }

        return $this->ok($this->shape($this->ticketByCode($code) ?? $t));
    }

    public function reply(string $code): ResponseInterface
    {
        $t = $this->ticketScoped($code);
        if (! $t) {
            return $this->fail('Ticket not found', 404);
        }
        $in = $this->json();
        if ($in === null) {
            return $this->fail('Invalid JSON body', 400);
        }
        $body = trim((string) ($in['body'] ?? ''));
        if ($body === '') {
            return $this->fail('body is required', 422);
        }
        if (TicketIntake::bodyTooLong($body)) {
            return $this->fail('body must be at most ' . TicketIntake::BODY_MAX_BYTES . ' bytes', 422);
        }
        $kind = ($in['kind'] ?? 'reply') === 'note' ? 'note' : 'reply';
        if ($kind === 'note' && ! $this->isAgent()) {
            return $this->fail('Only agents can add private notes', 403);
        }

        $now = date('Y-m-d H:i:s');
        $this->db->table('ticket_messages')->insert([
            'ticket_id' => $t['id'], 'kind' => $kind, 'user_id' => (int) $this->me['id'],
            'body'      => $body, 'attachments' => '[]', 'created_at' => $now,
        ]);

        $set = ['updated_at' => $now];
        $to  = $t['status'];
        if ($kind === 'reply') {
            if ($this->isAgent()) {
                // Staff reply: the first response, as from the ticket page or by email.
                $set += TicketTransitions::firstResponse($t, $now);
            } elseif ($t['status'] === TicketStatus::Pending->value) {
                // The requester answered what we were waiting on: the clock
                // resumes, as for a portal or email reply.
                $to = TicketStatus::Open->value;
            }
            if ($t['status'] === TicketStatus::New->value) {
                $to = TicketStatus::Open->value;
            }
        }
        $fresh = (new TicketTransitions())->change($t, $to, (int) $this->me['id'], [
            'set'    => $set, 'now' => $now, 'guard' => false, 'note' => false,
            'notify' => false, 'automations' => false,
        ])['ticket'];
        if ($kind === 'reply') {
            TicketIntake::notifyReply($fresh, (int) $this->me['id'], (string) $this->me['name']);
            $this->notifyRequesterOfReply($fresh, $body);
        }
        $this->fireUpdated((int) $t['id']);

        return $this->ok(['ok' => true, 'code' => $t['code'], 'kind' => $kind], 201);
    }

    // ---------- helpers ----------

    /**
     * One ticket, as the API represents it.
     */
    protected function shape(array $t): array
    {
        $users = $this->users();
        $sla   = th_sla($t);

        return [
            'code'         => $t['code'],
            'subject'      => $t['subject'],
            'status'       => $t['status'],
            'priority'     => $t['priority'],
            'type'         => $t['type'],
            'category'     => $t['category'],
            'source'       => $t['source'],
            'requester'    => $users[(int) $t['requester_id']]['name'] ?? null,
            'requester_id' => (int) $t['requester_id'],
            'assignee'     => $t['agent_id'] ? ($users[(int) $t['agent_id']]['name'] ?? null) : null,
            'agent_id'     => $t['agent_id'] ? (int) $t['agent_id'] : null,
            'group_id'     => (int) $t['group_id'],
            'tags'         => json_decode($t['tags'] ?? '[]', true) ?: [],
            'cc'           => TicketCc::emails((int) $t['id']),
            'escalated'    => (bool) $t['escalated'],
            'sla'          => ['state' => $sla['state'], 'percent_used' => round($sla['pct'], 1), 'due_at' => $t['res_due']],
            'created_at'   => $t['created_at'],
            'updated_at'   => $t['updated_at'],
            'resolved_at'  => $t['resolved_at'],
            'url'          => site_url('app/tickets/' . $t['code']),
        ];
    }

    /**
     * Messages for a ticket; agents see all of them, requesters only what the portal shows.
     */
    private function messageList(int $ticketId): array
    {
        $users = $this->users();
        $rows  = $this->db->table('ticket_messages')->where('ticket_id', $ticketId)->orderBy('created_at')->orderBy('id')->get()->getResultArray();

        return array_values(array_map(static fn ($m) => [
            'id'      => (int) $m['id'],
            'kind'    => $m['kind'],
            'author'  => $m['user_id'] ? ($users[(int) $m['user_id']]['name'] ?? null) : null,
            'user_id' => $m['user_id'] ? (int) $m['user_id'] : null,
            'body'    => $m['body'],
            // Pasted inline images are parked on the first message for storage
            // only; they are reachable through the message body that embeds
            // them, never listed here (that listing used to leak images pasted
            // into private notes to requester tokens).
            'attachments' => array_values(array_map(
                static fn ($a) => ['name' => $a['n'] ?? '', 'bytes' => (int) ($a['s'] ?? 0), 'url' => isset($a['f']) ? site_url('files/' . $a['f']) : null],
                array_filter(json_decode($m['attachments'] ?? '[]', true) ?: [], static fn ($a) => empty($a['inline'])),
            )),
            'created_at' => $m['created_at'],
        ], $this->isAgent() ? $rows : array_filter($rows, 'th_requester_visible')));
    }
}
