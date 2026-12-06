<?php

namespace App\Controllers;

use App\Filters\SessionUser;
use App\Libraries\AutomationEngine;
use App\Libraries\Mailer;
use App\Libraries\NotificationPrefs;
use App\Libraries\TicketAccess;
use App\Libraries\TicketIntake;
use App\Libraries\UploadName;
use App\Libraries\Users;
use CodeIgniter\Controller;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\CLIRequest;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Psr\Log\LoggerInterface;
use Throwable;

abstract class BaseController extends Controller
{
    /**
     * @var CLIRequest|IncomingRequest
     */
    protected $request;

    protected $helpers = ['tickethub', 'form', 'url'];
    protected BaseConnection $db;
    protected $session;
    protected ?array $me = null;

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
            $this->tryRememberedLogin();
        }
        if ($uid = $this->session->get('user_id')) {
            $this->me = $this->db->table('users')->where('id', $uid)->get()->getRowArray();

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
     * A shared password rule for every place a password can be set.
     */
    public static function passwordProblem(string $password, string $email = ''): ?string
    {
        if (strlen($password) < 12) {
            return 'Use at least 12 characters.';
        }
        $lower = strtolower($password);
        $local = strtolower(explode('@', $email)[0] ?? '');
        $deny  = ['password', 'passw0rd', 'tickethub', 'letmein', 'welcome', 'qwerty', '123456'];

        foreach ($deny as $bad) {
            if (str_contains($lower, $bad)) {
                return 'That password is too easy to guess.';
            }
        }
        if ($local !== '' && strlen($local) > 3 && str_contains($lower, $local)) {
            return 'Do not use your email address in the password.';
        }

        return null;
    }

    /**
     * Invalidate remembered devices and rotate the session after a credential change.
     */
    protected function invalidateOtherSessions(): void
    {
        if ($this->me) {
            $this->db->table('users')->where('id', $this->me['id'])->update([
                'remember_selector' => null, 'remember_validator' => null, 'remember_expires' => null,
            ]);
        }
        $this->response->deleteCookie('th_remember');
        $this->session->regenerate(true);
    }

    /**
     * Log in from the remember-me cookie (selector:validator).
     */
    private function tryRememberedLogin(): void
    {
        $cookie = (string) ($this->request->getCookie('th_remember') ?? '');
        if ($cookie === '' || substr_count($cookie, ':') !== 1) {
            return;
        }
        [$selector, $validator] = explode(':', $cookie, 2);
        $user                   = $this->db->table('users')->where('remember_selector', $selector)->get()->getRowArray();
        if (! $user || ! (int) $user['active'] || ! hash_equals((string) $user['remember_validator'], hash('sha256', $validator))) {
            return;
        }
        // Server-side expiry: the cookie's own Max-Age is attacker-controllable.
        if (empty($user['remember_expires']) || strtotime($user['remember_expires']) < time()) {
            $this->db->table('users')->where('id', $user['id'])->update([
                'remember_selector' => null, 'remember_validator' => null, 'remember_expires' => null,
            ]);
            $this->response->deleteCookie('th_remember');

            return;
        }
        // A cookie minted from a local-password sign-in must not outlive a
        // later "require single sign-on" policy that covers this account.
        if (in_array($user['auth_provider'] ?? 'local', ['local', '', null], true)
            && Users::localPasswordBlocked($user)) {
            $this->db->table('users')->where('id', $user['id'])->update([
                'remember_selector' => null, 'remember_validator' => null, 'remember_expires' => null,
            ]);
            $this->response->deleteCookie('th_remember');

            return;
        }
        $this->session->regenerate();
        $this->session->set(['user_id' => (int) $user['id'], 'role' => $user['role'], 'name' => $user['name'], 'session_epoch' => (int) ($user['session_epoch'] ?? 0)]);
        $this->issueRememberCookie((int) $user['id']); // rotate the validator on every use
    }

    protected function issueRememberCookie(int $userId): void
    {
        $selector  = bin2hex(random_bytes(9));
        $validator = bin2hex(random_bytes(24));
        $this->db->table('users')->where('id', $userId)->update([
            'remember_selector'  => $selector,
            'remember_validator' => hash('sha256', $validator),
            'remember_expires'   => date('Y-m-d H:i:s', time() + 30 * 86400),
        ]);
        // Secure flag follows the actual request scheme so it is set once on HTTPS.
        $this->response->setCookie(
            'th_remember',
            $selector . ':' . $validator,
            30 * 86400,
            '',
            '/',
            '',
            $this->request->isSecure(),
            true,
            null,
            'Strict',
        );
    }

    protected function clearRememberCookie(): void
    {
        if ($this->me) {
            $this->db->table('users')->where('id', $this->me['id'])->update([
                'remember_selector' => null, 'remember_validator' => null, 'remember_expires' => null,
            ]);
        }
        $this->response->deleteCookie('th_remember');
    }

    /**
     * Validate + store uploaded files; returns [{n: original, f: stored, s: bytes}, ...].
     */
    protected function storeUploads(string $field = 'files'): array
    {
        $allowed = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'pdf', 'txt', 'log', 'csv', 'doc', 'docx', 'xls', 'xlsx', 'zip', 'json', 'eml', 'msg'];
        $dir     = WRITEPATH . 'uploads/tickets';
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $stored = [];
        $files  = $this->request->getFileMultiple($field) ?? [];
        if (count($files) > 10) {
            $this->toast(lang('Common.upload.tooMany'), 'warn');
            $files = array_slice($files, 0, 10);
        }

        foreach ($files as $file) {
            if (! $file || ! $file->isValid() || $file->hasMoved()) {
                continue;
            }
            $ext      = strtolower($file->getClientExtension() ?: $file->guessExtension());
            $original = UploadName::clean((string) $file->getClientName());
            if (! in_array($ext, $allowed, true)) {
                $this->toast(lang('Common.upload.badType', [$original]), 'warn');

                continue;
            }
            if ($file->getSize() > 10 * 1024 * 1024) {
                $this->toast(lang('Common.upload.tooLarge', [$original]), 'warn');

                continue;
            }
            $size = $file->getSize();
            $name = bin2hex(random_bytes(16)) . '.' . $ext;
            $file->move($dir, $name);
            $stored[] = ['n' => $original, 'f' => $name, 's' => $size];
        }

        return $stored;
    }

    protected function isAgentRole(?array $u = null): bool
    {
        $u ??= $this->me;

        return $u && in_array($u['role'], ['Administrator', 'Supervisor', 'Agent'], true);
    }

    protected function isAdmin(): bool
    {
        return ($this->me['role'] ?? '') === 'Administrator';
    }

    /**
     * Visibility scope: Administrators see everything; agents and supervisors see
     * their own group's queue plus anything assigned directly to them.
     */
    protected function canSeeTicket(array $t): bool
    {
        if (! $this->me) {
            return false;
        }
        if ($this->isAdmin()) {
            return true;
        }
        $me = (int) $this->me['id'];
        // Requesters (API tokens can belong to one) see their own tickets, plus
        // their organization's when it shares tickets: one rule, TicketAccess.
        // Group membership means nothing for them.
        if (! $this->isAgentRole()) {
            return TicketAccess::requesterCanSee($this->me, $t);
        }
        $myGroup = (int) ($this->me['group_id'] ?? 0);
        $tGroup  = (int) ($t['group_id'] ?? 0);

        return ($myGroup > 0 && $tGroup === $myGroup)
            || (int) ($t['agent_id'] ?? 0) === $me;
    }

    /**
     * Filter a ticket array down to what the current agent may see.
     */
    protected function scopeTickets(array $tickets): array
    {
        if ($this->isAdmin()) {
            return $tickets;
        }

        return array_values(array_filter($tickets, fn ($t) => $this->canSeeTicket($t)));
    }

    /**
     * The same visibility rule as canSeeTicket(), as a WHERE clause on a tickets
     * query builder, so lists and counts can be done in SQL instead of loading
     * every ticket and filtering in PHP. $alias is the table alias if any.
     *
     * @param mixed $builder
     */
    protected function scopeWhere($builder, string $alias = '')
    {
        if ($this->isAdmin()) {
            return $builder;
        }
        $p  = $alias !== '' ? $alias . '.' : '';
        $me = (int) ($this->me['id'] ?? 0);
        if (! $this->isAgentRole()) {
            return TicketAccess::scope($builder, $this->me, $alias);
        }
        $myGroup = (int) ($this->me['group_id'] ?? 0);
        $builder->groupStart()->where($p . 'agent_id', $me);
        if ($myGroup > 0) {
            $builder->orWhere($p . 'group_id', $myGroup);
        }

        return $builder->groupEnd();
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
    /**
     * A service request waiting on an approval cannot be resolved or closed
     * by anyone — not even a supervisor — until the approval is decided with
     * Approve/Reject. Otherwise any agent could deliver something nobody
     * signed off on just by changing the status, and the decision would never
     * be recorded.
     */
    protected function approvalBlocksStatus(int $ticketId, string $newStatus): bool
    {
        if (! in_array($newStatus, ['Resolved', 'Closed'], true)) {
            return false;
        }

        return $this->db->table('ticket_approvals')
            ->where('ticket_id', $ticketId)->where('status', 'Pending')->countAllResults() > 0;
    }

    /**
     * Moving a finished ticket back to an open status is refused when it is a
     * rejected service request — otherwise reopen + resolve fulfils it with no
     * approval. Raising a new request is the way forward.
     */
    protected function rejectedBlocksStatus(array $t, string $newStatus): bool
    {
        return ! th_is_open($t)
            && ! in_array($newStatus, ['Resolved', 'Closed'], true)
            && TicketIntake::requestRejected((int) $t['id']);
    }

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

    /**
     * Agents this user may assign work to (own group for non-admins).
     */
    protected function assignableAgents(): array
    {
        $agents = $this->db->table('users')
            ->whereIn('role', ['Administrator', 'Supervisor', 'Agent'])
            ->where('active', 1)->orderBy('name')->get()->getResultArray();
        if ($this->isAdmin()) {
            return $agents;
        }

        return array_values(array_filter(
            $agents,
            fn ($a) => (int) $a['group_id'] === (int) ($this->me['group_id'] ?? 0) || (int) $a['id'] === (int) $this->me['id'],
        ));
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
        } catch (Throwable $e) {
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
            'agents'           => $this->db->table('users')->whereIn('role', ['Administrator', 'Supervisor', 'Agent'])->orderBy('id')->get()->getResultArray(),
            'requesters'       => $this->db->table('users')->where('role', 'Requester')->orderBy('name')->get()->getResultArray(),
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
        } catch (Throwable $e) {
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

    /**
     * Store one pasted/dropped image for the Markdown editor. Same rules as
     * storeUploads() but images only and 5 MB. The descriptor is also parked
     * on the ticket's first message (flagged inline, so it is not shown as a
     * chip) so /files/<name> is servable straight away — the file server only
     * hands out files that belong to a ticket the viewer may see.
     * Returns [stored name, error message].
     */
    protected function storeInlineImage(array $ticket, string $field = 'image'): array
    {
        $file = $this->request->getFile($field);
        if (! $file || ! $file->isValid()) {
            return [null, lang('Common.upload.noImage')];
        }
        $ext = strtolower($file->getClientExtension() ?: ($file->guessExtension() ?? ''));
        if (! in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true) || ! str_starts_with((string) $file->getMimeType(), 'image/')) {
            return [null, lang('Common.upload.imageType')];
        }
        if ($file->getSize() > 5 * 1024 * 1024) {
            return [null, lang('Common.upload.imageSize')];
        }
        $dir = WRITEPATH . 'uploads/tickets';
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        $size = $file->getSize();
        $file->move($dir, $name);

        $first = $this->db->table('ticket_messages')->where('ticket_id', (int) $ticket['id'])->orderBy('id')->limit(1)->get()->getRowArray();
        if ($first) {
            $atts   = json_decode($first['attachments'] ?? '[]', true) ?: [];
            $atts[] = ['n' => UploadName::clean((string) $file->getClientName(), $name), 'f' => $name, 's' => $size, 'inline' => 1];
            $this->db->table('ticket_messages')->where('id', $first['id'])->update(['attachments' => json_encode($atts)]);
        }

        return [$name, null];
    }

    /**
     * JSON for an editor AJAX call, carrying the rotated CSRF token in a header.
     */
    protected function editorJson(array $payload, int $status = 200)
    {
        return $this->response->setStatusCode($status)->setHeader('X-CSRF-TOKEN', csrf_hash())->setJSON($payload);
    }

    /**
     * Rendered Markdown for the editor's Preview tab.
     */
    protected function markdownPreview()
    {
        $body = (string) ($this->request->getPost('body') ?? '');
        $html = th_markdown($body);

        return $this->response->setHeader('X-CSRF-TOKEN', csrf_hash())
            ->setBody($html !== '' ? '<div class="prose-md">' . $html . '</div>' : '<p class="text-[13px] text-faint italic">' . esc(lang('Common.previewEmpty')) . '</p>');
    }

    protected function users(): array
    {
        static $cache = null;
        if ($cache === null) {
            $cache = [];

            foreach ($this->db->table('users')->get()->getResultArray() as $u) {
                $cache[(int) $u['id']] = $u;
            }
        }

        return $cache;
    }

    protected function userById(?int $id): ?array
    {
        return $id ? ($this->users()[$id] ?? null) : null;
    }

    // ---------- ticket domain helpers ----------

    protected function ticketByCode(string $code): ?array
    {
        return $this->db->table('tickets')->where('code', $code)->get()->getRowArray();
    }

    /**
     * Next ticket code. Only safe while TicketIntake::withCodeLock() is held —
     * createTicket() does that for you; prefer it over calling this directly.
     */
    protected function nextTicketCode(string $type): string
    {
        return TicketIntake::nextTicketCode($type);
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
            Mailer::sendTemplate(
                $trigger,
                $ticket,
                $this->userById((int) $ticket['requester_id']) ?? [],
                $ticket['agent_id'] ? $this->userById((int) $ticket['agent_id']) : null,
                $extra,
            );
        } catch (Throwable $e) {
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
            Mailer::sendTemplate(
                'Public reply sent',
                $ticket,
                $this->userById((int) $ticket['requester_id']) ?? [],
                $this->me,
                ['message' => $body],
            );
        } catch (Throwable $e) {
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
    protected function kbSuggestions(string $q, string $base)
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
        if ($t && ! $this->canSeeTicket($t)) {
            $this->toast(lang('Tickets.toast.otherTeam'), 'warn');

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
        $vote    = $vote === 'up' ? 'up' : 'down';
        $article = $this->db->table('articles')->where('id', $articleId)->get()->getRowArray();
        if (! $article) {
            return lang('Common.vote.gone');
        }

        $existing = $this->db->table('article_votes')
            ->where('article_id', $articleId)->where('user_id', $this->me['id'])->get()->getRowArray();

        if ($existing && $existing['vote'] === $vote) {
            $msg = lang('Common.vote.already');
        } elseif ($existing) {
            $this->db->table('article_votes')->where('id', $existing['id'])->update(['vote' => $vote, 'created_at' => date('Y-m-d H:i:s')]);
            $msg = lang('Common.vote.changed');
        } else {
            $this->db->table('article_votes')->insert([
                'article_id' => $articleId, 'user_id' => $this->me['id'],
                'vote'       => $vote, 'created_at' => date('Y-m-d H:i:s'),
            ]);
            $msg = lang($vote === 'up' ? 'Common.vote.up' : 'Common.vote.down');
        }

        // Totals are always derived from the votes table, never incremented blindly.
        $up   = $this->db->table('article_votes')->where('article_id', $articleId)->where('vote', 'up')->countAllResults();
        $down = $this->db->table('article_votes')->where('article_id', $articleId)->where('vote', 'down')->countAllResults();
        $this->db->table('articles')->where('id', $articleId)->update(['up_votes' => $up, 'down_votes' => $down]);

        return $msg;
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
            log_message('error', 'Automation event failed: {msg}', ['msg' => $e->getMessage()]);
        }
    }
}
