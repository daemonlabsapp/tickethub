<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Enums\Role;
use App\Filters\SessionUser;
use App\Libraries\ArticleVotes;
use App\Libraries\Attachments;
use App\Libraries\AutomationEngine;
use App\Libraries\MarkdownPreview;
use App\Libraries\NotificationPrefs;
use App\Libraries\PasswordPolicy;
use App\Libraries\RememberMe;
use App\Libraries\TicketAccess;
use App\Libraries\TicketIntake;
use App\Libraries\UserDirectory;
use CodeIgniter\Controller;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\HTTP\CLIRequest;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Session\Session;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * What every controller starts from: the signed-in user ($this->me, read
 * fresh each request, remembered-device sign-in included; profile columns
 * only, UserDirectory::SELF_COLUMNS), the ticket
 * visibility rules (TicketAccess) and the helpers that several controllers
 * share. The work itself lives in libraries — RememberMe, Attachments,
 * MarkdownPreview, UserDirectory, ArticleVotes, PasswordPolicy, TicketIntake —
 * and the methods here are thin wrappers that supply the request, the
 * response and the current user.
 */
abstract class BaseController extends Controller
{
    /**
     * @var CLIRequest|IncomingRequest
     */
    protected $request;

    protected $helpers = ['tickethub', 'form', 'url'];
    protected BaseConnection $db;
    protected Session $session;
    protected ?array $me = null;

    /**
     * users(), loaded once per request.
     *
     * @var array<int, array<string, mixed>>|null
     */
    private ?array $directory = null;

    public function initController(RequestInterface $request, ResponseInterface $response, LoggerInterface $logger)
    {
        parent::initController($request, $response, $logger);

        $this->db      = db_connect();
        $this->session = session();

        if (SessionUser::isLeakedApiSession($this->session)) {
            $this->session->destroy();
            $_SESSION = [];
        }
        if (! $this->session->get('user_id')) {
            $this->rememberMe()->signIn($this->session);
        }
        if ($uid = $this->session->get('user_id')) {
            // Profile columns only: $me is handed to every view. Code that needs
            // the password hash or 2FA secrets reads them itself (AccountController).
            $this->me = UserDirectory::self($this->db, (int) $uid);

            // Deactivation and role changes must bite immediately, not at next login.
            if (! $this->me || ! (int) $this->me['active']) {
                $this->clearRememberCookie();
                $this->session->destroy();
                $this->me = null;
            } elseif ($this->session->get('role') !== $this->me['role']) {
                $this->session->set('role', $this->me['role']);
            }
        }
    }

    /**
     * A shared password rule for every place a password can be set (PasswordPolicy).
     */
    public static function passwordProblem(string $password, string $email = ''): ?string
    {
        return PasswordPolicy::problem($password, $email);
    }

    // ---------- remembered devices (App\Libraries\RememberMe) ----------

    protected function rememberMe(): RememberMe
    {
        return new RememberMe($this->db, $this->request, $this->response);
    }

    /**
     * Invalidate remembered devices and rotate the session after a credential change.
     */
    protected function invalidateOtherSessions(): void
    {
        $this->rememberMe()->forget($this->me ? (int) $this->me['id'] : null);
        $this->session->regenerate(true);
    }

    protected function issueRememberCookie(int $userId): void
    {
        $this->rememberMe()->issue($userId);
    }

    protected function clearRememberCookie(): void
    {
        $this->rememberMe()->forget($this->me ? (int) $this->me['id'] : null);
    }

    // ---------- uploads and the Markdown editor ----------

    /**
     * Validate + store uploaded files; returns [{n: original, f: stored, s: bytes}, ...].
     * A file that is refused is reported in the toast.
     */
    protected function storeUploads(string $field = 'files'): array
    {
        [$stored, $warnings] = Attachments::store($this->request->getFileMultiple($field) ?? []);

        foreach ($warnings as $warning) {
            $this->toast($warning, 'warn');
        }

        return $stored;
    }

    /**
     * Store one pasted/dropped image for the Markdown editor (Attachments::storeInlineImage).
     * Returns [stored name, error message].
     */
    protected function storeInlineImage(array $ticket, string $field = 'image'): array
    {
        return Attachments::storeInlineImage($this->db, (int) $ticket['id'], $this->request->getFile($field), isset($this->me['id']) ? (int) $this->me['id'] : null);
    }

    /**
     * JSON for an editor AJAX call, carrying the rotated CSRF token in a header.
     */
    protected function editorJson(array $payload, int $status = 200): ResponseInterface
    {
        return $this->response->setStatusCode($status)->setHeader('X-CSRF-TOKEN', csrf_hash())->setJSON($payload);
    }

    /**
     * Rendered Markdown for the editor's Preview tab.
     */
    protected function markdownPreview(): ResponseInterface
    {
        return $this->response->setHeader('X-CSRF-TOKEN', csrf_hash())
            ->setBody(MarkdownPreview::html((string) ($this->request->getPost('body') ?? '')));
    }

    // ---------- the current user and ticket visibility (App\Libraries\TicketAccess) ----------

    protected function isAgentRole(?array $u = null): bool
    {
        $u ??= $this->me;

        return $u && in_array($u['role'], TicketAccess::AGENT_ROLES, true);
    }

    protected function isAdmin(): bool
    {
        return ($this->me['role'] ?? '') === Role::Administrator->value;
    }

    /**
     * Visibility scope: Administrators see everything; agents and supervisors see
     * their own group's queue plus anything assigned directly to them; requesters
     * (API tokens can belong to one) see their own tickets, plus their
     * organization's when it shares tickets.
     */
    protected function canSeeTicket(array $t): bool
    {
        return TicketAccess::canSee($this->me, $t);
    }

    /**
     * Filter a ticket array down to what the current user may see.
     */
    protected function scopeTickets(array $tickets): array
    {
        return TicketAccess::filterVisible($this->me, $tickets);
    }

    /**
     * The same visibility rule as canSeeTicket(), as a WHERE clause on a tickets
     * query builder, so lists and counts can be done in SQL instead of loading
     * every ticket and filtering in PHP. $alias is the table alias if any.
     */
    protected function scopeWhere(BaseBuilder $builder, string $alias = ''): BaseBuilder
    {
        return TicketAccess::visibleScope($builder, $this->me, $alias);
    }

    /**
     * May the current user hand a ticket to this agent?
     */
    protected function canAssignTo(?int $agentId): bool
    {
        if (! $agentId) {
            return true; // unassign is always allowed
        }

        foreach ($this->assignableAgents() as $a) {
            if ((int) $a['id'] === $agentId) {
                return true;
            }
        }

        return false;
    }

    /**
     * May the current user move a ticket into this group? Administrators: any
     * existing group. Everyone else: only their own group — or the group the
     * ticket is already in (a no-op move is not an escape).
     */
    protected function canUseGroup(int $groupId, ?array $ticket = null): bool
    {
        if ($groupId <= 0 || ! $this->db->table('groups')->where('id', $groupId)->countAllResults()) {
            return false;
        }
        if ($this->isAdmin()) {
            return true;
        }

        return $groupId === (int) ($this->me['group_id'] ?? 0)
            || ($ticket && $groupId === (int) ($ticket['group_id'] ?? 0));
    }

    /**
     * Re-read a ticket row with a row lock; call inside a transaction.
     */
    protected function lockTicket(int $id): ?array
    {
        return $this->db->query('SELECT * FROM tickets WHERE id = ? FOR UPDATE', [$id])->getRowArray();
    }

    // ---------- people (App\Libraries\UserDirectory: profile columns, never credentials) ----------

    /**
     * Agents this user may assign work to (own group for non-admins).
     */
    protected function assignableAgents(): array
    {
        $agents = UserDirectory::activeStaff($this->db);
        if ($this->isAdmin()) {
            return $agents;
        }

        return array_values(array_filter(
            $agents,
            fn ($a) => (int) $a['group_id'] === (int) ($this->me['group_id'] ?? 0) || (int) $a['id'] === (int) $this->me['id'],
        ));
    }

    /**
     * Everyone, keyed by id, with profile columns only (UserDirectory::COLUMNS).
     */
    protected function users(): array
    {
        return $this->directory ??= UserDirectory::all($this->db);
    }

    protected function userById(?int $id): ?array
    {
        return $id ? ($this->users()[$id] ?? null) : null;
    }

    protected function toast(string $msg, string $kind = 'ok'): void
    {
        $this->session->setFlashdata('toast', ['msg' => $msg, 'kind' => $kind]);
    }

    /**
     * Shared data every agent view needs (sidebar counts, current user). Counts respect the group scope.
     */
    protected function agentShared(): array
    {
        $awaiting = $this->db->table('changes')->where('state', 'Awaiting approval')->countAllResults();

        // Counts, not a full table load: open tickets in scope, and those past
        // their resolution target split by whether the clock is running. The
        // queue's "Past due" view and the dashboard count both; the header pill
        // shows them side by side ("16 past due · 3 paused") so the numbers agree.
        $now           = date('Y-m-d H:i:s');
        $pastDue       = fn () => $this->scopeWhere($this->db->table('tickets')->whereIn('status', TH_OPEN_STATES)->where('res_due <', $now));
        $openCount     = (int) $this->scopeWhere($this->db->table('tickets')->whereIn('status', TH_OPEN_STATES))->countAllResults();
        $overdue       = (int) $pastDue()->where('paused_at', null)->countAllResults();
        $pausedPastDue = (int) $pastDue()->where('paused_at IS NOT NULL', null, false)->countAllResults();

        $unread = 0;

        try {
            // Kinds the user switched off for In-app don't count towards the badge.
            $unread = (int) NotificationPrefs::excludeMuted(
                $this->db->table('notifications')->where('user_id', (int) $this->me['id'])->where('read_at', null),
                (int) $this->me['id'],
            )->countAllResults();
        } catch (DatabaseException $e) {
            // table not migrated yet — the bell just has no badge
        }

        // The bell's dot for computed items (breaches, approvals, announcements):
        // only when something is newer than this user's last "Mark all read".
        $attention = false;
        if ($unread === 0) {
            $seen      = SearchController::seenMarker((int) $this->me['id']);
            $prefs     = NotificationPrefs::load((int) $this->me['id']);
            $attention = (NotificationPrefs::inAppAllowed('sla_breach', $prefs)
                    && $pastDue()->where('res_due >', $seen['at'])->countAllResults() > 0)
                || (NotificationPrefs::inAppAllowed('change_approval', $prefs)
                    && $this->db->table('changes')->where('state', 'Awaiting approval')->where('id >', $seen['change'])->countAllResults() > 0);
            if (! $attention && NotificationPrefs::inAppAllowed('announcement', $prefs)) {
                $ann       = SearchController::currentAnnouncement($this->db);
                $attention = $ann !== null && (string) $ann['created_at'] > $seen['at'];
            }
        }

        return [
            'me'               => $this->me,
            'isAdmin'          => $this->isAdmin(),
            'assignableAgents' => $this->assignableAgents(),
            'navOpenCount'     => $openCount,
            'navApprovals'     => $awaiting,
            'overdueCount'     => $overdue,
            'pausedPastDue'    => $pausedPastDue,
            'notifAttention'   => $attention,
            'unreadCount'      => $unread,
            'groups'           => $this->db->table('groups')->orderBy('id')->get()->getResultArray(),
            'agents'           => UserDirectory::staff($this->db),
            'requesters'       => UserDirectory::requesters($this->db),
            'cannedList'       => $this->cannedResponses(),
            'ticketFields'     => $this->db->table('ticket_fields')->orderBy('id')->get()->getResultArray(),
            'ticketTemplates'  => $this->ticketTemplates(),
        ];
    }

    /**
     * Ticket templates for the new-ticket modal; empty until that migration has run.
     */
    protected function ticketTemplates(): array
    {
        try {
            return $this->db->table('ticket_templates')->orderBy('name')->get()->getResultArray();
        } catch (DatabaseException $e) {
            return [];
        }
    }

    /**
     * Canned responses this agent may use: global ones, their group's, and
     * their own personal ones. Before the scope migration every row is global.
     */
    protected function cannedResponses(): array
    {
        $b = $this->db->table('canned_responses');
        if ($this->db->fieldExists('scope', 'canned_responses')) {
            $me = (int) ($this->me['id'] ?? 0);
            $g  = (int) ($this->me['group_id'] ?? 0);
            $b->groupStart()->where('scope', 'global')
                ->orGroupStart()->where('scope', 'personal')->where('owner_id', $me)->groupEnd();
            if ($g > 0) {
                $b->orGroupStart()->where('scope', 'group')->where('group_id', $g)->groupEnd();
            }
            $b->groupEnd()->orderBy("FIELD(scope,'personal','group','global')", '', false);
        }

        return $b->orderBy('title')->get()->getResultArray();
    }

    // ---------- ticket domain helpers ----------

    protected function ticketByCode(string $code): ?array
    {
        return $this->db->table('tickets')->where('code', $code)->get()->getRowArray();
    }

    /**
     * Persist an in-app notification for each user (the bell). The current user
     * is never told about their own action.
     */
    protected function notifyUsers(array $userIds, string $kind, string $title, ?string $url = null, ?int $ticketId = null, string $body = ''): void
    {
        TicketIntake::notifyUsers($userIds, $kind, $title, $url, $ticketId, (int) ($this->me['id'] ?? 0) ?: null, $body);
    }

    /**
     * Tell the group's supervisors/administrators that a request awaits their decision.
     */
    protected function notifyApprovalRequested(int $ticketId, string $requiredOf): void
    {
        $t = $this->db->table('tickets')->where('id', $ticketId)->get()->getRowArray();
        if (! $t) {
            return;
        }
        $ids = array_map('intval', array_column(TicketIntake::groupApprovers((int) $t['group_id']), 'id'));
        $this->notifyUsers($ids, 'approval', $t['code'] . ' needs ' . $requiredOf . ' approval', site_url('app/tickets/' . $t['code']), $ticketId, $t['subject']);
    }

    /**
     * Fire a notification template for a ticket; never throws.
     */
    protected function notify(string $trigger, array $ticket, array $extra = []): void
    {
        try {
            service('mailer')->sendTemplate(
                $trigger,
                $ticket,
                $this->userById((int) $ticket['requester_id']) ?? [],
                $ticket['agent_id'] ? $this->userById((int) $ticket['agent_id']) : null,
                $extra,
            );
        } catch (Throwable $e) {
            // Deliberately broad: a notification failure must never undo the ticket change it reports.
            log_message('error', 'notify({trigger}) failed: {msg}', ['trigger' => $trigger, 'msg' => $e->getMessage()]);
        }
    }

    /**
     * Email the requester about a public reply written by someone else: an
     * agent, a watcher or (organization sharing) a colleague. The writer is
     * {{agent.name}} in the template. Nobody is emailed about their own reply.
     */
    protected function notifyRequesterOfReply(array $ticket, string $body): void
    {
        if ((int) ($ticket['requester_id'] ?? 0) === (int) ($this->me['id'] ?? 0)) {
            return;
        }

        try {
            service('mailer')->sendTemplate(
                'Public reply sent',
                $ticket,
                $this->userById((int) $ticket['requester_id']) ?? [],
                $this->me,
                ['message' => $body],
            );
        } catch (Throwable $e) {
            // Deliberately broad: a notification failure must never undo the reply it reports.
            log_message('error', 'Reply notify failed: {msg}', ['msg' => $e->getMessage()]);
        }
    }

    protected function addSystemNote(int $ticketId, string $body): void
    {
        $this->db->table('ticket_messages')->insert([
            'ticket_id' => $ticketId, 'kind' => 'system', 'user_id' => $this->me['id'] ?? null,
            'body'      => $body, 'attachments' => '[]', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('tickets')->where('id', $ticketId)->update(['updated_at' => date('Y-m-d H:i:s')]);

        // Every path that parks a request behind an approver writes this exact
        // note (catalog, portal). Hooking it here means the approvers are told
        // without each caller having to remember to say so.
        if (preg_match('/^Waiting on (.+) approval$/', $body, $m)) {
            $this->notifyApprovalRequested($ticketId, $m[1]);
        }
    }

    /**
     * Store posted custom-field values (inputs named cf_{id}) for a ticket.
     * Upserts, so the same call serves creation and later edits; with
     * $clearEmpty an emptied input removes the stored value.
     */
    protected function saveCustomFields(int $ticketId, string $audience, bool $clearEmpty = false): void
    {
        $fields = $this->db->table('ticket_fields')->where($audience, 1)->get()->getResultArray();

        foreach ($fields as $f) {
            $value = $this->request->getPost('cf_' . $f['id']);
            if ($f['type'] === 'Checkbox') {
                $value = $value ? 'Yes' : 'No';
            }
            if ($value === null || trim((string) $value) === '') {
                if ($clearEmpty && $value !== null) {
                    $this->db->table('ticket_field_values')->where('ticket_id', $ticketId)->where('field_id', $f['id'])->delete();
                }

                continue;
            }
            $this->db->query(
                'INSERT INTO ticket_field_values (ticket_id, field_id, value) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE value = VALUES(value)',
                [$ticketId, (int) $f['id'], mb_substr(trim((string) $value), 0, 2000)],
            );
        }
    }

    /**
     * Render the KB deflection panel for a query, or nothing when no match.
     */
    protected function kbSuggestions(string $q, string $base): ResponseInterface|string
    {
        $results = th_kb_suggest(
            $this->db->table('articles')->where('status', 'Published')->get()->getResultArray(),
            $q,
        );

        return $results
            ? view('agent/_kb_suggestions', ['results' => $results, 'base' => $base])
            : $this->response->setBody('');
    }

    /**
     * Fetch by code, refusing anything outside the caller's group scope.
     * Shared rather than owned by the ticket controller: the JSON API has to
     * apply exactly the same visibility rule or the two drift apart.
     */
    protected function ticketScoped(string $code): ?array
    {
        $t = $this->ticketByCode($code);
        // Out of scope reads exactly like missing: the answer must not tell
        // anyone which codes exist in other teams' queues.
        if (! $t || ! $this->canSeeTicket($t)) {
            $this->toast(lang('Tickets.toast.notFound'), 'warn');

            return null;
        }

        return $t;
    }

    protected function createTicket(array $o): array
    {
        return (new TicketIntake((int) ($this->me['id'] ?? 0)))->create($o);
    }

    /**
     * Record one vote per person per article (changeable, never stackable)
     * and recount the totals. Returns a message for the toast.
     */
    protected function recordVote(int $articleId, string $vote): string
    {
        return ArticleVotes::record($this->db, $articleId, (int) $this->me['id'], $vote);
    }

    /**
     * Fire "Ticket is updated" automations for one or more tickets; never fatal.
     */
    protected function fireUpdated(array|int $ticketIds): void
    {
        try {
            $engine = new AutomationEngine();

            foreach ((array) $ticketIds as $id) {
                $engine->event('Ticket is updated', (int) $id);
            }
        } catch (Throwable $e) {
            // Deliberately broad: an automation rule that fails must not fail the update that triggered it.
            log_message('error', 'Automation event failed: {msg}', ['msg' => $e->getMessage()]);
        }
    }
}
