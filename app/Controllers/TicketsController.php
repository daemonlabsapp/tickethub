<?php

namespace App\Controllers;

use App\Libraries\Approvals;
use App\Libraries\Audit;
use App\Libraries\ReplyGuard;
use App\Libraries\SlaPolicy;
use App\Libraries\TicketCc;
use App\Libraries\TicketIntake;
use App\Libraries\TicketValues;
use DateTimeImmutable;
use Throwable;

class TicketsController extends BaseController
{
    private const SAVED_VIEWS = ['all', 'mine', 'group', 'unassigned', 'overdue', 'escalated', 'closed', 'every'];

    /**
     * Views whose predicate lives in PHP (th_sla) rather than the query.
     */
    private const PHP_VIEWS = ['overdue'];

    /**
     * List filters carried on the query string, saved views and the export link.
     */
    private const FILTER_KEYS = ['q', 'status', 'priority', 'type', 'category', 'source', 'group', 'agent', 'org', 'sort'];

    /**
     * Organizations exist once another module's migration has added users.org_id.
     */
    private function orgFilterAvailable(): bool
    {
        static $ok = null;

        return $ok ??= $this->db->fieldExists('org_id', 'users') && $this->db->tableExists('organizations');
    }

    /**
     * Views this agent can pick: their own, plus anything shared with the team.
     */
    private function savedViews(): array
    {
        return $this->db->query(
            'SELECT v.*, u.name AS owner FROM saved_views v JOIN users u ON u.id = v.user_id
             WHERE v.user_id = ? OR v.shared = 1 ORDER BY v.shared ASC, v.name ASC',
            [(int) $this->me['id']],
        )->getResultArray();
    }

    public function saveView()
    {
        $name = trim((string) $this->request->getPost('name'));
        if ($name === '') {
            $this->toast(lang('Tickets.toast.viewNameMissing'), 'warn');

            return redirect()->back();
        }

        // Store the filter query rather than parsed columns: whatever filters the
        // list grows later are captured automatically.
        $qs = [];

        foreach (array_merge(['view'], self::FILTER_KEYS) as $k) {
            $v = $this->request->getPost($k);
            if ($v !== null && $v !== '') {
                $qs[$k] = $v;
            }
        }

        $this->db->table('saved_views')->insert([
            'user_id'    => (int) $this->me['id'],
            'name'       => mb_substr($name, 0, 40),
            'query'      => mb_substr(http_build_query($qs), 0, 500),
            'shared'     => $this->request->getPost('shared') ? 1 : 0,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->toast(lang('Tickets.toast.viewSaved', ['name' => $name]));

        return redirect()->to('/app/tickets?' . http_build_query($qs));
    }

    public function deleteView(int $id)
    {
        // Own views only — a shared view is still owned by whoever made it.
        $this->db->table('saved_views')->where('id', $id)->where('user_id', (int) $this->me['id'])->delete();
        $ok = $this->db->affectedRows() > 0;
        $this->toast(lang($ok ? 'Tickets.toast.viewRemoved' : 'Tickets.toast.viewNotYours'), $ok ? 'ok' : 'warn');

        return redirect()->to('/app/tickets');
    }

    /**
     * Saved-view predicate as SQL. The PHP-only views get their open-state pre-filter here.
     *
     * @param mixed $b
     */
    private function applyViewWhere($b, string $view): void
    {
        $me      = (int) $this->me['id'];
        $myGroup = (int) ($this->me['group_id'] ?? 0);

        switch ($view) {
            case 'mine':       $b->whereIn('status', TH_OPEN_STATES)->where('agent_id', $me);
                break;

            case 'group':      $b->whereIn('status', TH_OPEN_STATES)->where('group_id', $myGroup);
                break;

            case 'unassigned': $b->whereIn('status', TH_OPEN_STATES)->where('agent_id', null);
                break;

            case 'escalated':  $b->whereIn('status', TH_OPEN_STATES)->where('escalated', 1);
                break;

            case 'closed':     $b->whereIn('status', ['Resolved', 'Closed']);
                break;

            case 'every':      break;

            default:           $b->whereIn('status', TH_OPEN_STATES); // all, overdue
        }
    }

    /**
     * One query for every saved-view badge.
     */
    private function viewCounts(): array
    {
        $me      = (int) $this->me['id'];
        $myGroup = (int) ($this->me['group_id'] ?? 0);
        $now     = $this->db->escape(date('Y-m-d H:i:s'));
        $open    = "status IN ('New','Open','Pending')";
        $row     = $this->scopeWhere($this->db->table('tickets'))->select(
            "COALESCE(SUM({$open}),0) AS c_all,
             COALESCE(SUM({$open} AND agent_id = {$me}),0) AS c_mine,
             COALESCE(SUM({$open} AND group_id = {$myGroup}),0) AS c_group,
             COALESCE(SUM({$open} AND agent_id IS NULL),0) AS c_unassigned,
             COALESCE(SUM({$open} AND res_due <= {$now}),0) AS c_overdue,
             COALESCE(SUM({$open} AND escalated = 1),0) AS c_escalated,
             COALESCE(SUM(status IN ('Resolved','Closed')),0) AS c_closed,
             COUNT(*) AS c_every",
            false,
        )->get()->getRowArray() ?? [];

        $counts = [];

        foreach (self::SAVED_VIEWS as $v) {
            $counts[$v] = (int) ($row['c_' . $v] ?? 0);
        }

        return $counts;
    }

    /**
     * The list, filtered in SQL. Returns [rows, view, counts, total, page].
     * With $paginate the rows are one page (LIMIT/OFFSET unless a PHP-side view
     * predicate is active, in which case the page is sliced after filtering).
     */
    private function filtered(bool $paginate = true, int $perPage = 25): array
    {
        $r    = $this->request;
        $view = in_array($r->getGet('view'), self::SAVED_VIEWS, true) ? $r->getGet('view') : 'all';

        $b = $this->scopeWhere($this->db->table('tickets'));
        $this->applyViewWhere($b, $view);

        foreach (['status', 'priority', 'type', 'category', 'source'] as $k) {
            if (($v = (string) $r->getGet($k)) !== '') {
                $b->where($k, $v);
            }
        }
        if ($g = (int) $r->getGet('group')) {
            $b->where('group_id', $g);
        }
        if (($a = (string) $r->getGet('agent')) !== '') {
            $a === 'none' ? $b->where('agent_id', null) : $b->where('agent_id', (int) $a);
        }
        // Organization: a property of the requester, so it is applied through
        // the users row rather than a column on tickets.
        if (($org = (int) $r->getGet('org')) && $this->orgFilterAvailable()) {
            $b->where('requester_id IN (SELECT id FROM users WHERE org_id = ' . $org . ')', null, false);
        }
        if ($q = trim((string) $r->getGet('q'))) {
            // Wildcards are escaped for LIKE ... ESCAPE '!' here and the value is
            // SQL-quoted exactly once (by the builder's binding, or escape()).
            // escapeLikeString() SQL-escapes as well, so with escape() on top
            // "O'Brien" was searched for with a backslash in it and found nothing.
            $esc  = self::likeEscape($q);
            $like = $this->db->escape('%' . $esc . '%');
            $b->groupStart()
                ->like('subject', $esc)->orLike('code', $esc)->orLike('tags', $esc)
                ->orWhere('requester_id IN (SELECT id FROM users WHERE name LIKE ' . $like . " ESCAPE '!')", null, false)
                ->orWhere('id IN (SELECT ticket_id FROM ticket_messages WHERE kind = \'description\' AND body LIKE ' . $like . " ESCAPE '!')", null, false)
                ->groupEnd();
        }

        $phpFilter = in_array($view, self::PHP_VIEWS, true);
        $total     = $phpFilter ? 0 : (int) $b->countAllResults(false);

        $sort = $r->getGet('sort') ?: 'sla';
        match ($sort) {
            'created'  => $b->orderBy('created_at', 'DESC'),
            'updated'  => $b->orderBy('updated_at', 'DESC'),
            'priority' => $b->orderBy("FIELD(priority,'Urgent','High','Medium','Low')", '', false)->orderBy('res_due', 'ASC'),
            default    => $b->orderBy('res_due', 'ASC'),
        };
        $b->orderBy('id', 'DESC');

        $page = max(1, (int) ($r->getGet('page') ?: 1));
        if (! $phpFilter) {
            if ($paginate) {
                $page = min($page, max(1, (int) ceil($total / $perPage)));
                $b->limit($perPage, ($page - 1) * $perPage);
            }
            $list = $b->get()->getResultArray();
        } else {
            $list = $b->get()->getResultArray();
            if ($view === 'overdue') {
                $list = array_values(array_filter($list, static fn ($t) => th_sla($t)['remaining'] <= 0));
            }
            $total = count($list);
            if ($paginate) {
                $page = min($page, max(1, (int) ceil($total / $perPage)));
                $list = array_slice($list, ($page - 1) * $perPage, $perPage);
            }
        }

        return [$list, $view, $this->viewCounts(), $total, $page];
    }

    public function index()
    {
        $perPage                               = 25;
        [$list, $view, $counts, $total, $page] = $this->filtered(true, $perPage);

        // last message per ticket for the row meta
        $lastMsgs = [];
        $ids      = array_column($list, 'id');
        if ($ids) {
            foreach ($this->db->table('ticket_messages')->whereIn('ticket_id', $ids)->orderBy('created_at')->orderBy('id')->get()->getResultArray() as $m) {
                $lastMsgs[(int) $m['ticket_id']] = $m;
            }
        }

        $filters = [];

        foreach (self::FILTER_KEYS as $k) {
            $filters[$k] = (string) $this->request->getGet($k);
        }
        $filters['sort'] = $filters['sort'] ?: 'sla';

        return view('agent/tickets', $this->agentShared() + [
            'title'      => lang('Tickets.list.title'), 'nav' => 'tickets',
            'list'       => $list, 'view' => $view, 'counts' => $counts,
            'savedViews' => $this->savedViews(),
            'page'       => $page, 'perPage' => $perPage, 'total' => $total,
            'users'      => $this->users(), 'lastMsgs' => $lastMsgs,
            'filters'    => $filters,
            'orgs'       => $this->orgFilterAvailable() ? $this->db->table('organizations')->orderBy('name')->get()->getResultArray() : [],
        ]);
    }

    public function export()
    {
        [$list] = $this->filtered(false);
        $users  = $this->users();
        $out    = fopen('php://temp', 'r+b');
        fputcsv($out, ['Code', 'Subject', 'Requester', 'Assignee', 'Status', 'Priority', 'Type', 'Category', 'Source', 'Created', 'Resolution due', 'SLA state']);

        foreach ($list as $t) {
            // Subjects and names come from requesters (portal, inbound email):
            // neutralise anything a spreadsheet would run as a formula.
            fputcsv($out, ReportsController::csvRow([
                $t['code'], $t['subject'],
                $users[(int) $t['requester_id']]['name'] ?? '',
                $t['agent_id'] ? ($users[(int) $t['agent_id']]['name'] ?? '') : 'Unassigned',
                $t['status'], $t['priority'], $t['type'], $t['category'], $t['source'],
                $t['created_at'], $t['res_due'], th_sla($t)['state'],
            ]));
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $this->response
            ->setHeader('Content-Type', 'text/csv')
            ->setHeader('Content-Disposition', 'attachment; filename="tickethub-tickets-' . date('Ymd-His') . '.csv"')
            ->setBody($csv);
    }

    public function create()
    {
        $p = $this->request->getPost();
        if (empty($p['subject']) || empty($p['body'])) {
            $this->toast(lang('Tickets.toast.needSubjectBody'), 'warn');

            return redirect()->back();
        }
        // The requester picker starts empty, so a missing or unknown id must not
        // become ticket #0's owner.
        $requesterId = (int) ($p['requester_id'] ?? 0);
        if ($requesterId <= 0 || ! $this->userById($requesterId)) {
            $this->toast(lang('Tickets.toast.chooseRequester'), 'warn');

            return redirect()->back()->withInput();
        }
        $agentId = ($p['agent_id'] ?? '') !== '' ? (int) $p['agent_id'] : null;
        $groupId = ($p['group_id'] ?? '') !== '' ? (int) $p['group_id'] : null; // null = route automatically
        if (! $this->canAssignTo($agentId)) {
            $this->toast(lang('Tickets.toast.cannotAssignTickets'), 'warn');

            return redirect()->back();
        }
        if ($groupId !== null && ! $this->canUseGroup($groupId)) {
            $this->toast(lang('Tickets.toast.cannotFileGroup'), 'warn');

            return redirect()->back();
        }
        // Closed lists: these values end up in class names, filters and reports.
        // Omitted fields still get the defaults.
        [$values, $badField] = TicketValues::resolve($p);
        if ($badField !== null) {
            $this->toast($this->badValueMessage($badField), 'warn');

            return redirect()->back()->withInput();
        }
        $t = $this->createTicket([
            'subject'      => $p['subject'], 'body' => $p['body'],
            'requester_id' => $requesterId,
            // Coalesced: any caller that omits a key (API, a trimmed form) should
            // get the default, not a 500.
            'agent_id'    => $agentId,
            'group_id'    => $groupId,
            'priority'    => $values['priority'], 'type' => $values['type'],
            'category'    => $values['category'], 'source' => $values['source'],
            'attachments' => $this->storeUploads(),
        ]);
        $this->saveCustomFields((int) $t['id'], 'agents');
        // Started from a template: its task list comes along.
        if ($tplId = (int) ($p['template_id'] ?? 0)) {
            $tpl = $this->db->table('ticket_templates')->where('id', $tplId)->get()->getRowArray();
            if ($tpl && TicketIntake::addTemplateTasks((int) $t['id'], $tpl)) {
                $this->addSystemNote((int) $t['id'], 'Tasks added from template "' . $tpl['name'] . '"');
            }
        }
        $this->toast(lang('Tickets.toast.created', ['code' => $t['code']]));

        return redirect()->to('/app/tickets/' . $t['code']);
    }

    /**
     * "Priority must be one of Urgent, High, Medium, Low" in the viewer's
     * language (TicketValues::message() is the English one the API returns).
     * Category names are admin-entered data and stay as they are.
     */
    private function badValueMessage(string $field): string
    {
        helper('i18n');
        $vocab   = ['priority' => 'Common.priority.', 'type' => 'Common.type.', 'source' => 'Modals.source.'][$field] ?? null;
        $allowed = array_map(
            static fn ($v) => $vocab !== null ? th_t($vocab . $v, (string) $v) : (string) $v,
            TicketValues::allowed($field),
        );

        return lang('Tickets.toast.badValue', [
            'field'   => th_t('Tickets.field.' . $field, ucfirst($field)),
            'allowed' => implode(', ', $allowed),
        ]);
    }

    /**
     * Approvals::decisionProblem() explains a refusal in English (its tests
     * pin that text); show the known ones in the viewer's language and pass
     * anything new through unchanged.
     */
    private static function approvalProblemText(string $problem): string
    {
        $keys = [
            'Only supervisors and administrators can decide approvals'                                               => 'Tickets.toast.decideRole',
            'You cannot decide an approval on your own request — another supervisor or administrator must'           => 'Tickets.toast.decideOwn',
            'You raised this request, so you cannot approve or reject it — another supervisor or administrator must' => 'Tickets.toast.decideRaised',
        ];

        return isset($keys[$problem]) ? lang($keys[$problem]) : $problem;
    }

    public function show(string $code)
    {
        $t = $this->ticketScoped($code);
        if (! $t) {
            $this->toast(lang('Tickets.toast.notFound'), 'warn');

            return redirect()->to('/app/tickets');
        }

        $messages       = $this->db->table('ticket_messages')->where('ticket_id', $t['id'])->orderBy('created_at')->orderBy('id')->get()->getResultArray();
        $tasks          = $this->db->table('ticket_tasks')->where('ticket_id', $t['id'])->orderBy('id')->get()->getResultArray();
        $assetIds       = array_column($this->db->table('ticket_assets')->where('ticket_id', $t['id'])->get()->getResultArray(), 'asset_id');
        $linkedAssets   = $assetIds ? $this->db->table('assets')->whereIn('id', $assetIds)->get()->getResultArray() : [];
        $allAssets      = $this->db->table('assets')->orderBy('name')->get()->getResultArray();
        $requesterCount = $this->db->table('tickets')->where('requester_id', $t['requester_id'])->countAllResults();
        // Same policy th_sla_targets() takes the targets from.
        $slaName = SlaPolicy::forPriority((string) $t['priority'])['name'] ?? 'Default policy';

        $links       = $this->ticketLinks((int) $t['id']);
        $timeEntries = $this->db->query(
            'SELECT e.*, u.name AS who FROM ticket_time_entries e JOIN users u ON u.id = e.user_id
             WHERE e.ticket_id = ? ORDER BY e.spent_on DESC, e.id DESC',
            [(int) $t['id']],
        )->getResultArray();
        $watchers = $this->db->query(
            'SELECT u.* FROM ticket_watchers w JOIN users u ON u.id = w.user_id WHERE w.ticket_id = ? ORDER BY u.name',
            [(int) $t['id']],
        )->getResultArray();
        $approval        = $this->pendingApproval((int) $t['id']);
        $approvalHistory = $this->db->table('ticket_approvals')->where('ticket_id', $t['id'])->orderBy('id')->get()->getResultArray();

        // Custom-field values keyed by field id, for the editable Details card.
        $fieldValueMap = [];

        foreach ($this->db->table('ticket_field_values')->where('ticket_id', $t['id'])->get()->getResultArray() as $fv) {
            $fieldValueMap[(int) $fv['field_id']] = (string) $fv['value'];
        }

        // Change linkage is another migration's column; the sidebar only offers
        // it once that has run.
        $hasChanges = $this->db->fieldExists('change_id', 'tickets');
        $changes    = $hasChanges
            ? $this->db->table('changes')->whereNotIn('state', ['Completed', 'Rejected', 'Cancelled'])->orderBy('code')->get()->getResultArray()
            : [];
        if ($hasChanges && ! empty($t['change_id'])) {
            // Keep the linked change selectable even when it has since closed.
            $found = false;

            foreach ($changes as $c) {
                if ((int) $c['id'] === (int) $t['change_id']) {
                    $found = true;
                    break;
                }
            }
            if (! $found && ($cur = $this->db->table('changes')->where('id', (int) $t['change_id'])->get()->getRowArray())) {
                $changes[] = $cur;
            }
        }

        return view('agent/ticket', $this->agentShared() + [
            'title'       => $t['code'], 'nav' => 'tickets',
            'approval'    => $approval, 'approvalHistory' => $approvalHistory, 'watchers' => $watchers,
            'ccList'      => TicketCc::forTicket((int) $t['id']),
            'timeEntries' => $timeEntries, 'links' => $links,
            'timeTotal'   => array_sum(array_column($timeEntries, 'minutes')),
            // No Approve/Reject buttons for someone the decision would refuse
            // (not a supervisor, or the request is theirs / was raised by them).
            'canDecide' => $approval
                ? Approvals::decisionProblem($this->me, $t, $approval) === null
                : in_array($this->me['role'] ?? '', Approvals::DECIDER_ROLES, true),
            'canTemplate'   => in_array($this->me['role'] ?? '', ['Administrator', 'Supervisor'], true) && $this->db->tableExists('ticket_templates'),
            'cannedScoped'  => $this->db->fieldExists('scope', 'canned_responses'),
            't'             => $t, 'messages' => $messages, 'tasks' => $tasks,
            'linkedAssets'  => $linkedAssets, 'allAssets' => $allAssets,
            'users'         => $this->users(), 'requesterCount' => $requesterCount,
            'slaName'       => $slaName,
            'problems'      => $this->db->table('problems')->orderBy('code')->get()->getResultArray(),
            'hasChanges'    => $hasChanges, 'changes' => $changes,
            'fieldValueMap' => $fieldValueMap,
            // A reply held back by the send-time check (holdReply()): its text
            // goes back into the composer.
            'draft'       => is_array($d = $this->session->getFlashdata('composer_draft')) ? $d : null,
            'fieldValues' => $this->db->query(
                'SELECT f.label, v.value FROM ticket_field_values v JOIN ticket_fields f ON f.id = v.field_id WHERE v.ticket_id = ? ORDER BY f.id',
                [(int) $t['id']],
            )->getResultArray(),
        ]);
    }

    public function message(string $code)
    {
        $t = $this->ticketScoped($code);
        if (! $t) {
            return redirect()->to('/app/tickets');
        }
        $body = trim((string) $this->request->getPost('body'));
        $kind = $this->request->getPost('kind') === 'note' ? 'note' : 'reply';

        // Send-time check: hold a public reply back when someone else replied
        // (or the status moved) after this agent loaded the page. Checked once
        // here, before any upload is stored, and again under the row lock below.
        if ($kind === 'reply' && ($stale = $this->replyStaleness($t)) !== null) {
            return $this->holdReply($code, $stale, []);
        }
        $atts = $this->storeUploads();
        if ($body === '' && ! $atts) {
            $this->toast(lang('Tickets.toast.nothingToSend'), 'warn');

            return redirect()->back();
        }
        if ($body === '') {
            $body = '(attachment)';
        }

        $now = date('Y-m-d H:i:s');

        // The status side-effects depend on the row as it is right now, so the
        // read and the write share a transaction and a row lock.
        $this->db->transStart();
        $t = $this->lockTicket((int) $t['id']) ?? $t;
        // Two agents pressing Send at the same moment: the second one to get
        // the lock sees the first one's reply here.
        if ($kind === 'reply' && ($stale = $this->replyStaleness($t)) !== null) {
            $this->db->transComplete(); // nothing written yet

            return $this->holdReply($code, $stale, $atts);
        }
        $row = [
            'ticket_id' => $t['id'], 'kind' => $kind, 'user_id' => $this->me['id'],
            'body'      => $body, 'attachments' => json_encode($atts), 'created_at' => $now,
        ];
        if (TicketIntake::hasMessageFormat()) {
            $row['format'] = 'markdown';
        }
        $this->db->table('ticket_messages')->insert($row);
        $upd = ['updated_at' => $now];

        if (! $t['agent_id']) {
            $upd['agent_id'] = $this->me['id'];
            $this->addSystemNote((int) $t['id'], 'Assigned to ' . $this->me['name']);
        }
        if ($kind === 'reply') {
            if (! $t['responded_at']) {
                $upd['responded_at'] = $now;
            }
            if ($t['status'] === 'New') {
                $upd['status'] = 'Open';
            }
        }
        $heldOpen = false;
        if ($this->request->getPost('resolve_on_send') && $this->approvalBlocksStatus((int) $t['id'], 'Resolved')) {
            $heldOpen = true;
        } elseif ($this->request->getPost('resolve_on_send')) {
            $upd['status']      = 'Resolved';
            $upd['resolved_at'] = $now;
            $this->addSystemNote((int) $t['id'], 'Status changed to Resolved');
        }
        $upd = th_status_change($t, $upd);
        $this->db->table('tickets')->where('id', $t['id'])->update($upd);
        $this->db->transComplete();

        $fresh = array_merge($t, $upd);
        if ($kind === 'reply') {
            $this->notify('Public reply sent', $fresh, ['message' => $body, 'format' => $row['format'] ?? 'text']);
            TicketIntake::notifyReply($fresh, (int) $this->me['id'], $this->me['name']);
        }
        if (($upd['status'] ?? '') === 'Resolved') {
            $this->notify('Status → Resolved', $fresh);
        }
        $this->fireUpdated((int) $t['id']);
        if ($heldOpen) {
            $this->toast(lang('Tickets.toast.replyHeldOpen'), 'warn');
        } else {
            $this->toast(lang($kind === 'reply' ? 'Tickets.toast.replySent' : 'Tickets.toast.noteSaved'));
        }

        return redirect()->to('/app/tickets/' . $code);
    }

    /**
     * What arrived since the composer was rendered (its seen_id / seen_status
     * fields), or null when the reply can go out. Forms without seen_id are
     * never held.
     */
    private function replyStaleness(array $t): ?array
    {
        $seenId = ReplyGuard::parseSeenId($this->request->getPost('seen_id'));
        if ($seenId === null) {
            return null;
        }
        $seenStatus = (string) $this->request->getPost('seen_status');
        if (! isset(TH_STATUS[$seenStatus])) {
            $seenStatus = null;
        }
        $since = $this->db->table('ticket_messages')->select('id, kind, user_id')
            ->where('ticket_id', (int) $t['id'])->where('id >', $seenId)
            ->get()->getResultArray();

        return ReplyGuard::staleness($seenId, $seenStatus, (string) $t['status'], $since);
    }

    /**
     * Back to the ticket without posting: warn, and hand the draft to the next
     * page load (flashdata; the composer re-renders it). Uploads already
     * stored for this attempt are removed, since the form cannot carry them back.
     */
    private function holdReply(string $code, array $stale, array $storedFiles)
    {
        foreach ($storedFiles as $f) {
            $path = WRITEPATH . 'uploads/tickets/' . basename((string) ($f['f'] ?? ''));
            if (($f['f'] ?? '') !== '' && is_file($path)) {
                @unlink($path);
            }
        }
        $files = array_filter(
            $this->request->getFileMultiple('files') ?? [],
            static fn ($file) => $file && $file->getError() !== UPLOAD_ERR_NO_FILE,
        );

        if ($stale['type'] === 'reply' && $stale['user_id'] === (int) $this->me['id']) {
            // Their own reply from another tab, or a double-clicked Send.
            $msg = lang('Tickets.collision.repliedSelf');
        } elseif ($stale['type'] === 'reply') {
            $who = $stale['user_id'] ? ($this->userById($stale['user_id'])['name'] ?? '') : '';
            $msg = $who !== ''
                ? lang('Tickets.collision.replied', ['name' => ReplyGuard::firstName($who)])
                : lang('Tickets.collision.repliedSomeone');
        } else {
            helper('i18n');
            $msg = lang('Tickets.collision.status', ['status' => th_t('Common.status.' . $stale['status'], $stale['status'])]);
        }
        if ($files) {
            $msg .= ' ' . lang('Tickets.collision.reattach');
        }

        $this->session->setFlashdata('composer_draft', [
            'body'    => mb_substr((string) $this->request->getPost('body'), 0, 65000),
            'resolve' => (bool) $this->request->getPost('resolve_on_send'),
            'why'     => $msg,
        ]);
        $this->toast($msg, 'warn');

        return redirect()->to('/app/tickets/' . $code);
    }

    /**
     * GET app/tickets/{code}/presence?typing=0|1 — polled by presence.js while
     * the ticket is open and the tab visible. Records this agent as viewing
     * (or typing) and lists the other agents on the ticket. GET on purpose: a
     * background POST would rotate the CSRF token under the page's forms.
     */
    public function presence(string $code)
    {
        $this->response->setHeader('Cache-Control', 'no-store, max-age=0');
        $t = $this->ticketByCode($code);
        // Same visibility rule as the ticket page, without ticketScoped()'s
        // toast: a flash message set by a background poll would surface on
        // whatever page the agent opens next.
        if (! $t || ! $this->canSeeTicket($t)) {
            return $this->response->setStatusCode(404)->setJSON(['error' => 'not_found']);
        }
        $others = ReplyGuard::record((int) $t['id'], $this->me, $this->request->getGet('typing') === '1');

        return $this->response->setJSON(['others' => $others, 'ttl' => ReplyGuard::TTL]);
    }

    /**
     * resolved_at follows the status: set when resolving, kept when closing a
     * resolved ticket (closing is not a second resolution), cleared only when
     * the ticket goes back to an open state.
     */
    private function resolvedAtFor(array $t, string $status, string $now): array
    {
        if ($status === 'Resolved') {
            return ['resolved_at' => $now];
        }
        if (in_array($status, TH_OPEN_STATES, true)) {
            return ['resolved_at' => null];
        }
        if ($status === 'Closed' && empty($t['resolved_at'])) {
            return ['resolved_at' => $now]; // closed straight from open: this is the resolution
        }

        return [];
    }

    public function update(string $code)
    {
        $t = $this->ticketScoped($code);
        if (! $t) {
            return redirect()->to('/app/tickets');
        }
        $field = (string) $this->request->getPost('field');
        $value = (string) $this->request->getPost('value');
        $now   = date('Y-m-d H:i:s');
        $back  = redirect()->to('/app/tickets/' . $code);

        $this->db->transStart();
        $t     = $this->lockTicket((int) $t['id']) ?? $t;
        $upd   = ['updated_at' => $now];
        $notes = [];      // system notes to write with the update
        $after = [];      // notifications, sent once the transaction is done
        $fail  = function (string $msg) use ($back) {
            $this->db->transComplete(); // nothing written yet
            $this->toast($msg, 'warn');

            return $back;
        };

        switch ($field) {
            case 'agent':
                $agentId = $value !== '' ? (int) $value : null;
                if (! $this->canAssignTo($agentId)) {
                    return $fail(lang('Tickets.toast.cannotAssignThis'));
                }
                $upd['agent_id'] = $agentId;
                $notes[]         = $agentId ? 'Assigned to ' . ($this->userById($agentId)['name'] ?? '?') : 'Unassigned';
                if ($agentId && $agentId !== (int) $this->me['id']) {
                    $after[] = function () use ($t, $upd, $agentId) {
                        $fresh = array_merge($t, $upd);
                        $this->notify('Ticket assigned', $fresh);
                        $this->notifyUsers([$agentId], 'assigned', $t['code'] . ' assigned to you by ' . $this->me['name'], site_url('app/tickets/' . $t['code']), (int) $t['id'], $t['subject']);
                    };
                }
                break;

            case 'group':
                $groupId = (int) $value;
                if (! $this->canUseGroup($groupId, $t)) {
                    return $fail(lang('Tickets.toast.cannotMoveThis'));
                }
                $upd['group_id'] = $groupId;
                $g               = $this->db->table('groups')->where('id', $groupId)->get()->getRowArray();
                $notes[]         = 'Moved to ' . ($g['name'] ?? '?');
                break;

            case 'status':
                if (! isset(TH_STATUS[$value])) {
                    return $fail(lang('Tickets.toast.invalid.status'));
                }
                if ($this->approvalBlocksStatus((int) $t['id'], $value)) {
                    return $fail(lang('Tickets.toast.awaitingApproval'));
                }
                if ($this->rejectedBlocksStatus($t, $value)) {
                    return $fail(lang('Tickets.toast.rejectedStaysClosed'));
                }
                $upd['status'] = $value;
                $upd += $this->resolvedAtFor($t, $value, $now);
                $upd     = th_status_change($t, $upd);
                $notes[] = 'Status changed to ' . $value;
                if ($value === 'Resolved') {
                    $after[] = fn () => $this->notify('Status → Resolved', array_merge($t, $upd));
                }
                break;

            case 'priority':
            case 'type':
            case 'category':
                // Whitelist: these values are rendered into class names and attributes.
                $allowed = match ($field) {
                    'priority' => array_keys(TH_PRIORITY),
                    'type'     => ['Incident', 'Service request'],
                    default    => array_merge(th_categories(), [(string) $t['category']]), // active ones, plus keeping the current (maybe deactivated) one
                };
                if (! in_array($value, $allowed, true)) {
                    return $fail(lang('Tickets.toast.invalid.' . $field));
                }
                $upd[$field] = $value;
                $notes[]     = ucfirst($field) . ' set to ' . $value;
                break;

            case 'subject':
                if (trim($value) === '') {
                    return $fail(lang('Tickets.toast.subjectEmpty'));
                }
                $upd['subject'] = mb_substr(trim($value), 0, 250);
                $notes[]        = 'Subject edited';
                break;

            case 'problem':
                $upd['problem_id'] = $value !== '' ? (int) $value : null;
                if ($value !== '') {
                    $p = $this->db->table('problems')->where('id', (int) $value)->get()->getRowArray();
                    if (! $p) {
                        return $fail(lang('Tickets.toast.problemGone'));
                    }
                    $notes[] = 'Linked to problem ' . $p['code'];
                } else {
                    $notes[] = 'Unlinked from problem';
                }
                break;

            case 'change':
                if (! $this->db->fieldExists('change_id', 'tickets')) {
                    return $fail(lang('Tickets.toast.changeUnavailable'));
                }
                $upd['change_id'] = $value !== '' ? (int) $value : null;
                if ($value !== '') {
                    $c = $this->db->table('changes')->where('id', (int) $value)->get()->getRowArray();
                    if (! $c) {
                        return $fail(lang('Tickets.toast.changeGone'));
                    }
                    $notes[] = 'Linked to change ' . $c['code'];
                } else {
                    $notes[] = 'Unlinked from change';
                }
                break;

            default:
                $this->db->transComplete();

                return $back;
        }

        $this->db->table('tickets')->where('id', $t['id'])->update($upd);

        foreach ($notes as $n) {
            $this->addSystemNote((int) $t['id'], $n);
        }
        $this->db->transComplete();

        foreach ($after as $fn) {
            $fn();
        }
        $this->fireUpdated((int) $t['id']);
        $this->toast(lang('Tickets.toast.updated'));

        return $back;
    }

    /**
     * Custom-field values from the editable Details card (inputs cf_{id}).
     */
    public function fields(string $code)
    {
        $t = $this->ticketScoped($code);
        if (! $t) {
            return redirect()->to('/app/tickets');
        }
        $this->saveCustomFields((int) $t['id'], 'agents', true);
        $this->addSystemNote((int) $t['id'], 'Details updated by ' . $this->me['name']);
        $this->fireUpdated((int) $t['id']);
        $this->toast(lang('Tickets.toast.detailsSaved'));

        return redirect()->to('/app/tickets/' . $code);
    }

    public function resolve(string $code)
    {
        $t = $this->ticketScoped($code);
        if ($t && $this->approvalBlocksStatus((int) $t['id'], 'Resolved')) {
            $this->toast(lang('Tickets.toast.awaitingApproval'), 'warn');

            return redirect()->to('/app/tickets/' . $t['code']);
        }
        if ($t) {
            $this->db->transStart();
            $t = $this->lockTicket((int) $t['id']) ?? $t;
            $this->db->table('tickets')->where('id', $t['id'])->update(th_status_change($t, [
                'status' => 'Resolved', 'resolved_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
            ]));
            $this->addSystemNote((int) $t['id'], 'Status changed to Resolved');
            $this->db->transComplete();
            $this->notify('Status → Resolved', array_merge($t, ['status' => 'Resolved']));
            $this->fireUpdated((int) $t['id']);
            $this->toast(lang('Tickets.toast.resolved', ['code' => $t['code']]));
        }

        return redirect()->back();
    }

    public function reopen(string $code)
    {
        $t = $this->ticketScoped($code);
        if ($t && $this->rejectedBlocksStatus($t, 'Open')) {
            $this->toast(lang('Tickets.toast.rejectedStaysClosed'), 'warn');

            return redirect()->back();
        }
        if ($t) {
            $this->db->transStart();
            $t = $this->lockTicket((int) $t['id']) ?? $t;
            $this->db->table('tickets')->where('id', $t['id'])->update(th_status_change($t, ['status' => 'Open', 'resolved_at' => null, 'updated_at' => date('Y-m-d H:i:s')]));
            $this->addSystemNote((int) $t['id'], 'Ticket reopened');
            $this->db->transComplete();
            $this->fireUpdated((int) $t['id']);
            $this->toast(lang('Tickets.toast.reopened', ['code' => $t['code']]));
        }

        return redirect()->back();
    }

    public function escalate(string $code)
    {
        $t = $this->ticketScoped($code);
        if ($t) {
            $priority = $t['priority'] === 'Urgent' ? 'Urgent' : 'High';
            $upd      = ['escalated' => 1, 'priority' => $priority, 'updated_at' => date('Y-m-d H:i:s')];
            $this->db->table('tickets')->where('id', $t['id'])->update($upd);
            $this->addSystemNote((int) $t['id'], 'Escalated to ' . $priority . ' priority by ' . $this->me['name']);
            // Email + bell for the group's supervisors and the assignee, then the
            // "updated" automation event.
            TicketIntake::notifyEscalation(array_merge($t, $upd), (int) $this->me['id'], 'Escalated by ' . $this->me['name']);
            $this->toast(lang('Tickets.toast.escalated'), 'warn');
        }

        return redirect()->back();
    }

    public function delete(string $code)
    {
        $t = $this->ticketScoped($code);
        if ($t) {
            $this->deleteTicketRows([(int) $t['id']]);
            $this->toast(lang('Tickets.toast.deleted', ['code' => $t['code']]), 'bad');
        }

        return redirect()->to('/app/tickets');
    }

    private function deleteTicketRows(array $ids): void
    {
        if (! $ids) {
            return;
        }
        $codes = array_column($this->db->table('tickets')->select('code')->whereIn('id', $ids)->get()->getResultArray(), 'code');

        // All or nothing: a failure part-way rolls everything back rather than
        // leaving a ticket without its conversation (or the reverse). The
        // foreign keys cascade these too; deleting them explicitly keeps the
        // order obvious and works on a database not yet migrated.
        $this->db->transException(true)->transBegin();

        try {
            foreach (['ticket_messages', 'ticket_tasks', 'ticket_assets', 'ticket_field_values', 'ticket_watchers', 'ticket_cc',
                'ticket_time_entries', 'ticket_approvals', 'notifications', 'automation_runs', 'automation_log'] as $table) {
                $this->db->table($table)->whereIn('ticket_id', $ids)->delete();
            }
            $this->db->table('ticket_links')->groupStart()->whereIn('from_id', $ids)->orWhereIn('to_id', $ids)->groupEnd()->delete();
            $this->db->table('tickets')->whereIn('id', $ids)->delete();
            $this->db->transCommit();
        } catch (Throwable $e) {
            $this->db->transRollback();
            $this->db->resetTransStatus();

            throw $e;
        } finally {
            $this->db->transException(false);
        }

        // Audited here rather than in the callers: this is the one choke point for
        // both the single delete and the bulk action, and the conversation goes
        // with the ticket, so "who removed this?" has to stay answerable.
        Audit::log('ticket.deleted', implode(', ', $codes));
    }

    /**
     * $s escaped for a LIKE pattern with ESCAPE '!' (not SQL-quoted).
     */
    private static function likeEscape(string $s): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $s);
    }

    /**
     * Fold one ticket into another: conversation, tasks, time, watchers,
     * approvals and links move across; anything that would now point at itself
     * or duplicate an existing row is dropped. The source row is deleted.
     */
    /**
     * Moves everything from the source ticket onto the target and deletes the
     * source. Returns true when the two had different requesters: then the
     * source's conversation arrives as internal notes (so the target's
     * requester never sees another person's messages or attachments) and its
     * watchers are not carried over (so they never receive the target's replies).
     */
    private function mergeInto(int $srcId, array $tgt): bool
    {
        $tgtId          = (int) $tgt['id'];
        $src            = $this->db->table('tickets')->select('requester_id')->where('id', $srcId)->get()->getRowArray();
        $crossRequester = $src !== null && (int) $src['requester_id'] !== (int) $tgt['requester_id'];
        $this->db->query(
            $crossRequester
                ? "UPDATE ticket_messages SET ticket_id = ?, kind = IF(kind IN ('description','reply'),'note',kind) WHERE ticket_id = ?"
                : "UPDATE ticket_messages SET ticket_id = ?, kind = IF(kind='description','reply',kind) WHERE ticket_id = ?",
            [$tgtId, $srcId],
        );
        $this->db->table('ticket_tasks')->where('ticket_id', $srcId)->update(['ticket_id' => $tgtId]);
        $this->db->table('ticket_time_entries')->where('ticket_id', $srcId)->update(['ticket_id' => $tgtId]);
        $this->db->table('ticket_approvals')->where('ticket_id', $srcId)->update(['ticket_id' => $tgtId]);
        $this->db->table('ticket_assets')->where('ticket_id', $srcId)->delete();
        $this->db->table('ticket_field_values')->where('ticket_id', $srcId)->delete();

        // Watchers: carry over, minus the target's requester (already notified)
        // and anyone already watching (unique key) — but only between tickets of
        // the same requester; otherwise they would start getting a stranger's replies.
        if (! $crossRequester) {
            $this->db->query(
                'INSERT IGNORE INTO ticket_watchers (ticket_id, user_id, added_by, created_at)
                 SELECT ?, user_id, added_by, created_at FROM ticket_watchers WHERE ticket_id = ? AND user_id <> ?',
                [$tgtId, $srcId, (int) $tgt['requester_id']],
            );
        }
        $this->db->table('ticket_watchers')->where('ticket_id', $srcId)->delete();

        // Cc list: the same rule as watchers (and the target's limit still holds).
        if (! $crossRequester) {
            TicketCc::store($tgtId, TicketCc::emails($srcId));
        }
        $this->db->table('ticket_cc')->where('ticket_id', $srcId)->delete();

        // Links: anything between the pair vanishes; the rest are re-pointed,
        // skipping ones that would duplicate an existing link to the target.
        $this->db->query(
            'DELETE FROM ticket_links WHERE (from_id = ? AND to_id = ?) OR (from_id = ? AND to_id = ?)',
            [$srcId, $tgtId, $tgtId, $srcId],
        );
        $this->db->query('UPDATE IGNORE ticket_links SET from_id = ? WHERE from_id = ?', [$tgtId, $srcId]);
        $this->db->query('UPDATE IGNORE ticket_links SET to_id = ? WHERE to_id = ?', [$tgtId, $srcId]);
        $this->db->table('ticket_links')->where('from_id', $srcId)->orWhere('to_id', $srcId)->delete();

        try {
            $this->db->table('notifications')->where('ticket_id', $srcId)->update(['ticket_id' => $tgtId, 'url' => site_url('app/tickets/' . $tgt['code'])]);
        } catch (Throwable $e) {
            // notifications table missing — nothing to re-point
        }
        $this->db->table('tickets')->where('id', $srcId)->delete();

        return $crossRequester;
    }

    /**
     * Merge candidates: the same requester's other tickets first, then tickets
     * about the same thing from anyone. Scored so obvious duplicates float up.
     * Returns the modal fragment (used both for the initial list and live search).
     */
    public function mergeSearch(string $code)
    {
        $src = $this->ticketScoped($code);
        if (! $src) {
            return $this->response->setStatusCode(404, 'Not found');
        }

        $q          = trim((string) $this->request->getGet('q'));
        $candidates = $this->scopeWhere($this->db->table('tickets')->where('id !=', $src['id']))
            ->orderBy('updated_at', 'DESC')->limit(400)->get()->getResultArray();

        // Pull first messages once so we can compare descriptions too.
        $ids   = array_column($candidates, 'id');
        $ids[] = (int) $src['id'];
        $descs = [];

        foreach ($this->db->table('ticket_messages')->whereIn('ticket_id', $ids)->where('kind', 'description')->get()->getResultArray() as $m) {
            $descs[(int) $m['ticket_id']] = $m['body'];
        }

        $words = static fn (string $s): array => th_keywords($s);

        $srcWords = $words($src['subject'] . ' ' . ($descs[(int) $src['id']] ?? ''));
        $srcTags  = json_decode($src['tags'] ?? '[]', true) ?: [];
        $needle   = mb_strtolower($q);

        $scored = [];

        foreach ($candidates as $t) {
            // Explicit search filters first; without a query we rank everything.
            if ($q !== '') {
                $hay = mb_strtolower($t['code'] . ' ' . $t['subject'] . ' ' . ($descs[(int) $t['id']] ?? '')
                    . ' ' . ($this->users()[(int) $t['requester_id']]['name'] ?? ''));
                if (! str_contains($hay, $needle)) {
                    continue;
                }
            }

            $score   = 0;
            $reasons = [];

            if ((int) $t['requester_id'] === (int) $src['requester_id']) {
                $score += 45;
                $reasons[] = lang('Tickets.mergeWhy.sameRequester');
            }
            // One shared word is weak; the reason is only worth showing at two or more.
            $overlap = array_values(array_intersect($srcWords, $words($t['subject'] . ' ' . ($descs[(int) $t['id']] ?? ''))));
            if ($overlap) {
                $score += min(40, 5 + (count($overlap) - 1) * 12);
                if (count($overlap) >= 2) {
                    $reasons[] = lang('Tickets.mergeWhy.shared', [implode(', ', array_slice($overlap, 0, 3))]);
                }
            }
            if ($t['category'] === $src['category']) {
                $score += 8;
            }
            $tagOverlap = array_intersect($srcTags, json_decode($t['tags'] ?? '[]', true) ?: []);
            if ($tagOverlap) {
                $score += 10;
                $shownTags = array_slice(array_values($tagOverlap), 0, 2);
                $reasons[] = lang('Tickets.mergeWhy.tags', ['n' => count($shownTags), 'list' => implode(', ', $shownTags)]);
            }
            if ((int) $t['group_id'] === (int) $src['group_id']) {
                $score += 5;
            }
            // Recent activity is a mild tie-breaker; old tickets rarely merge.
            $ageDays = max(1, (time() - strtotime($t['updated_at'])) / 86400);
            $score += max(0, 10 - $ageDays);
            if (th_is_open($t)) {
                $score += 6;
            }

            if ($q === '' && ($score < 30 || ! $reasons)) {
                continue; // suggestions must be justifiable, not just recent
            }
            $scored[] = ['t' => $t, 'score' => (int) $score, 'why' => $reasons];
        }

        usort($scored, static fn ($a, $b) => $b['score'] <=> $a['score']);

        return view('agent/_merge_modal', [
            'src'      => $src, 'q' => $q,
            'results'  => array_slice($scored, 0, 12),
            'users'    => $this->users(),
            'listOnly' => $this->request->getGet('list') === '1',
        ]);
    }

    public function merge(string $code)
    {
        $src = $this->ticketScoped($code);
        $tgt = $this->ticketScoped((string) $this->request->getPost('target'));
        if (! $src || ! $tgt || $src['id'] === $tgt['id']) {
            $this->toast(lang('Tickets.toast.pickMergeTarget'), 'warn');

            return redirect()->back();
        }
        $this->db->transStart();
        $cross = $this->mergeInto((int) $src['id'], $tgt);
        Audit::log('ticket.merged', $src['code'] . ' → ' . $tgt['code'] . ($cross ? ' (different requesters: kept as notes)' : ''));
        $this->addSystemNote((int) $tgt['id'], $src['code'] . ' merged into this ticket by ' . $this->me['name']
            . ($cross ? ' — it had a different requester, so its messages were added as internal notes' : ''));
        $this->db->transComplete();
        $this->toast(lang($cross ? 'Tickets.toast.mergedCross' : 'Tickets.toast.merged', ['src' => $src['code'], 'tgt' => $tgt['code']]));

        return redirect()->to('/app/tickets/' . $tgt['code']);
    }

    /**
     * The open approval gating this ticket, if any.
     */
    private function pendingApproval(int $ticketId): ?array
    {
        return $this->db->table('ticket_approvals')
            ->where('ticket_id', $ticketId)->where('status', 'Pending')
            ->orderBy('id', 'DESC')->get()->getRowArray();
    }

    public function approveRequest(string $code)
    {
        return $this->decideRequest($code, 'Approved');
    }

    public function rejectRequest(string $code)
    {
        return $this->decideRequest($code, 'Rejected');
    }

    /**
     * Sign off (or turn down) a catalog request. Supervisors and administrators
     * decide, matching how change approvals already work — the catalog's
     * "Manager" / "System owner" labels describe who is accountable, but the
     * user model has no reporting line to resolve them to a person.
     */
    private function decideRequest(string $code, string $decision)
    {
        $t = $this->ticketScoped($code);
        if (! $t) {
            return redirect()->to('/app/tickets');
        }
        if (! in_array($this->me['role'] ?? '', ['Administrator', 'Supervisor'], true)) {
            $this->toast(lang('Tickets.toast.decideRole'), 'warn');

            return redirect()->to('/app/tickets/' . $code);
        }
        $ap = $this->pendingApproval((int) $t['id']);
        if (! $ap) {
            $this->toast(lang('Tickets.toast.nothingAwaiting'), 'warn');

            return redirect()->to('/app/tickets/' . $code);
        }
        // Same rule as change approvals: nobody signs off a request that is for
        // them or that they raised on someone else's behalf.
        if ($problem = Approvals::decisionProblem($this->me, $t, $ap)) {
            Audit::log('approval.self_decision_refused', $t['code']);
            $this->toast(self::approvalProblemText($problem), 'warn');

            return redirect()->to('/app/tickets/' . $code);
        }

        $now  = date('Y-m-d H:i:s');
        $note = trim((string) $this->request->getPost('note')) ?: null;
        $this->db->transStart();
        $t = $this->lockTicket((int) $t['id']) ?? $t;
        $this->db->table('ticket_approvals')->where('id', $ap['id'])->update([
            'status' => $decision, 'decided_by' => (int) $this->me['id'],
            'note'   => $note, 'decided_at' => $now,
        ]);

        if ($decision === 'Approved') {
            // The clock restarts here: a request should not burn its turnaround
            // sitting in a queue waiting for a signature it never had.
            [$fr, $res] = th_sla_targets($t['priority']);
            $this->db->table('tickets')->where('id', $t['id'])->update([
                'status'  => 'Open',
                'fr_due'  => date('Y-m-d H:i:s', th_due_at(time(), $fr, (int) $t['group_id'])),
                'res_due' => date('Y-m-d H:i:s', th_due_at(time(), $res, (int) $t['group_id'])),
                // Targets are recomputed from this moment, so the wait for the
                // approver is already accounted for — close the pause outright
                // rather than letting it keep accruing against a fresh deadline.
                'paused_at'      => null,
                'paused_seconds' => 0,
                'updated_at'     => $now,
            ]);
            $this->addSystemNote((int) $t['id'], 'Approved by ' . $this->me['name']
                . ($note ? ' — ' . $note : '') . '; SLA clock started');
        } else {
            $this->db->table('tickets')->where('id', $t['id'])->update(th_status_change($t, [
                'status' => 'Closed', 'resolved_at' => $now, 'updated_at' => $now,
            ]));
            $this->addSystemNote((int) $t['id'], 'Rejected by ' . $this->me['name'] . ($note ? ' — ' . $note : ''));
        }
        $this->db->transComplete();

        Audit::log('request.' . strtolower($decision), $code . ' — ' . $ap['required_of']);
        $fresh = array_merge($t, ['status' => $decision === 'Approved' ? 'Open' : 'Closed']);
        $this->notify($decision === 'Approved' ? 'Request approved' : 'Request rejected', $fresh, ['message' => $note ? 'Note from the approver: ' . $note : '']);

        // Mark read any "needs approval" bell entries for this ticket.
        try {
            $this->db->table('notifications')->where('ticket_id', $t['id'])->where('kind', 'approval')->where('read_at', null)->update(['read_at' => $now]);
        } catch (Throwable $e) {
            // optional
        }
        if ($t['agent_id']) {
            $this->notifyUsers([(int) $t['agent_id']], 'approval', $t['code'] . ' ' . strtolower($decision) . ' by ' . $this->me['name'], site_url('app/tickets/' . $t['code']), (int) $t['id'], $t['subject']);
        }
        $this->fireUpdated((int) $t['id']);
        $this->toast(lang($decision === 'Approved' ? 'Tickets.toast.approved' : 'Tickets.toast.rejected', ['code' => $t['code']]));

        return redirect()->to('/app/tickets/' . $code);
    }

    public function claim(string $code)
    {
        $t = $this->ticketScoped($code);
        if ($t) {
            $this->db->table('tickets')->where('id', $t['id'])->update(['agent_id' => $this->me['id'], 'updated_at' => date('Y-m-d H:i:s')]);
            $this->addSystemNote((int) $t['id'], 'Assigned to ' . $this->me['name']);
            $this->fireUpdated((int) $t['id']);
            $this->toast(lang('Tickets.toast.claimed', ['code' => $t['code']]));
        }

        return redirect()->back();
    }

    public function addWatcher(string $code)
    {
        $t      = $this->ticketScoped($code);
        $userId = (int) $this->request->getPost('user_id');
        if (! $t || ! $userId) {
            return redirect()->to('/app/tickets/' . $code);
        }
        $u = $this->db->table('users')->where('id', $userId)->where('active', 1)->get()->getRowArray();
        if (! $u) {
            $this->toast(lang('Tickets.toast.personUnavailable'), 'warn');

            return redirect()->to('/app/tickets/' . $code);
        }
        if ((int) $t['requester_id'] === $userId) {
            $this->toast(lang('Tickets.toast.watcherIsRequester', ['name' => $u['name']]), 'warn');

            return redirect()->to('/app/tickets/' . $code);
        }

        // The unique key makes a double-add harmless; catch so it is not a 500.
        try {
            $this->db->table('ticket_watchers')->insert([
                'ticket_id' => $t['id'], 'user_id' => $userId,
                'added_by'  => (int) $this->me['id'], 'created_at' => date('Y-m-d H:i:s'),
            ]);
            $this->addSystemNote((int) $t['id'], $u['name'] . ' added as a watcher by ' . $this->me['name']);
            $this->toast(lang('Tickets.toast.watcherAdded', ['name' => $u['name']]));
        } catch (Throwable $e) {
            $this->toast(lang('Tickets.toast.watcherExists', ['name' => $u['name']]), 'warn');
        }

        return redirect()->to('/app/tickets/' . $code);
    }

    public function removeWatcher(string $code, int $userId)
    {
        $t = $this->ticketScoped($code);
        if ($t) {
            $this->db->table('ticket_watchers')->where('ticket_id', $t['id'])->where('user_id', $userId)->delete();
            if ($this->db->affectedRows()) {
                $this->addSystemNote((int) $t['id'], ($this->userById($userId)['name'] ?? 'A watcher') . ' removed as a watcher by ' . $this->me['name']);
            }
            $this->toast(lang('Tickets.toast.watcherRemoved'));
        }

        return redirect()->to('/app/tickets/' . $code);
    }

    /**
     * Add one or more addresses (comma, semicolon or space separated) to the
     * ticket's Cc list. Agents only (agentAuth) and only on tickets they can
     * see; every address is checked (TicketCc::refusal) and the first refusal
     * is said, while the valid ones are still added.
     */
    public function addCc(string $code)
    {
        $t = $this->ticketScoped($code);
        if (! $t) {
            return redirect()->to('/app/tickets');
        }
        $raw   = mb_substr((string) $this->request->getPost('email'), 0, 2000);
        $parts = preg_split('/[\s,;]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (! $parts) {
            $this->toast(lang('Tickets.toast.ccEmpty'), 'warn');

            return redirect()->to('/app/tickets/' . $code);
        }
        $current = TicketCc::emails((int) $t['id']);
        $added   = [];
        $problem = null;

        foreach (array_slice($parts, 0, TicketCc::MAX + 5) as $p) {
            if ($why = TicketCc::refusal($p, $t, $current)) {
                $problem ??= $why;

                continue;
            }

            foreach (TicketCc::store((int) $t['id'], [$p], (int) $this->me['id']) as $e) {
                $added[]   = $e;
                $current[] = $e;
            }
        }
        if ($added) {
            $this->addSystemNote((int) $t['id'], implode(', ', $added) . ' added to Cc by ' . $this->me['name']);
            Audit::log('ticket.cc_added', $t['code'] . ' — ' . implode(', ', $added));
        }
        if ($problem !== null) {
            $this->toast($added ? lang('Tickets.toast.ccPartial', ['list' => implode(', ', $added), 'problem' => $problem]) : $problem, 'warn');
        } else {
            $this->toast(count($added) === 1 ? lang('Tickets.toast.ccAddedOne', [$added[0]]) : lang('Tickets.toast.ccAddedMany', [count($added)]));
        }

        return redirect()->to('/app/tickets/' . $code);
    }

    /**
     * Take an address off the Cc list (address in the POST body, not the URL).
     */
    public function removeCc(string $code)
    {
        $t = $this->ticketScoped($code);
        if (! $t) {
            return redirect()->to('/app/tickets');
        }
        $email = mb_strtolower(trim((string) $this->request->getPost('email')), 'UTF-8');
        if ($email !== '' && TicketCc::remove((int) $t['id'], $email)) {
            $this->addSystemNote((int) $t['id'], $email . ' removed from Cc by ' . $this->me['name']);
            Audit::log('ticket.cc_removed', $t['code'] . ' — ' . $email);
            $this->toast(lang('Tickets.toast.ccRemoved', [$email]));
        }

        return redirect()->to('/app/tickets/' . $code);
    }

    /**
     * Log effort against a ticket. Accepts "90", "1h30", "1h 30m" or "45m" —
     * agents record time between other tasks and should not have to convert it.
     */
    public function logTime(string $code)
    {
        $t = $this->ticketScoped($code);
        if (! $t) {
            return redirect()->to('/app/tickets');
        }
        $minutes = th_parse_minutes((string) $this->request->getPost('spent'));
        if ($minutes < 1) {
            $this->toast(lang('Tickets.toast.timeFormat'), 'warn');

            return redirect()->to('/app/tickets/' . $code);
        }
        $spentOn = (string) $this->request->getPost('spent_on');
        $d       = DateTimeImmutable::createFromFormat('!Y-m-d', $spentOn);
        if (! $d || $d->format('Y-m-d') !== $spentOn) {
            $spentOn = date('Y-m-d');
        }

        $minutes = min($minutes, 60 * 24);
        $note    = trim((string) $this->request->getPost('note')) ?: null;
        $this->db->table('ticket_time_entries')->insert([
            'ticket_id'  => $t['id'], 'user_id' => (int) $this->me['id'],
            'minutes'    => $minutes, 'spent_on' => $spentOn,
            'note'       => $note,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->addSystemNote((int) $t['id'], $this->me['name'] . ' logged ' . th_minutes($minutes) . ($note ? ' — ' . $note : ''));
        $this->toast(lang('Tickets.toast.timeLogged', ['time' => th_minutes($minutes), 'code' => $t['code']]));

        return redirect()->to('/app/tickets/' . $code);
    }

    public function deleteTime(string $code, int $entryId)
    {
        $t = $this->ticketScoped($code);
        if ($t) {
            // Own entries only, unless you supervise — a worklog others can edit
            // is not a worklog anyone can trust.
            $q = $this->db->table('ticket_time_entries')->where('id', $entryId)->where('ticket_id', $t['id']);
            if (! in_array($this->me['role'] ?? '', ['Administrator', 'Supervisor'], true)) {
                $q->where('user_id', (int) $this->me['id']);
            }
            $q->delete();
            $ok = $this->db->affectedRows() > 0;
            $this->toast(lang($ok ? 'Tickets.toast.timeRemoved' : 'Tickets.toast.timeNotYours'), $ok ? 'ok' : 'warn');
        }

        return redirect()->to('/app/tickets/' . $code);
    }

    /**
     * Links this ticket has, read from both ends. The stored row has a direction
     * (A blocks B); from the other side it reads as "blocked by", which is why
     * the label is resolved here rather than in the view.
     */
    private function ticketLinks(int $id): array
    {
        $rows = $this->db->query(
            'SELECT l.id, l.kind, l.from_id, l.to_id,
                    t.code, t.subject, t.status, t.priority, t.group_id, t.agent_id, t.requester_id
             FROM ticket_links l
             JOIN tickets t ON t.id = IF(l.from_id = ?, l.to_id, l.from_id)
             WHERE l.from_id = ? OR l.to_id = ?
             ORDER BY l.id DESC',
            [$id, $id, $id],
        )->getResultArray();

        $labels = [
            'related'   => ['related to', 'related to'],
            'duplicate' => ['duplicate of', 'duplicated by'],
            'blocks'    => ['blocks', 'blocked by'],
        ];

        foreach ($rows as &$r) {
            $outgoing   = (int) $r['from_id'] === $id;
            $r['label'] = $labels[$r['kind']][$outgoing ? 0 : 1];
        }

        // Only tickets the viewer's group scope allows.
        return array_values(array_filter($rows, fn ($r) => $this->canSeeTicket($r)));
    }

    public function linkTicket(string $code)
    {
        $t = $this->ticketScoped($code);
        if (! $t) {
            return redirect()->to('/app/tickets');
        }
        $other = $this->ticketByCode(trim((string) $this->request->getPost('code')));
        $kind  = $this->request->getPost('kind');
        $kind  = in_array($kind, ['related', 'duplicate', 'blocks'], true) ? $kind : 'related';

        if (! $other || (int) $other['id'] === (int) $t['id']) {
            $this->toast(lang('Tickets.toast.linkPickOther'), 'warn');

            return redirect()->to('/app/tickets/' . $code);
        }
        if (! $this->canSeeTicket($other)) {
            $this->toast(lang('Tickets.toast.otherTeam'), 'warn');

            return redirect()->to('/app/tickets/' . $code);
        }

        // The unique key is on (from_id, to_id), so check the mirror by hand.
        $exists = $this->db->table('ticket_links')
            ->groupStart()->where('from_id', $t['id'])->where('to_id', $other['id'])->groupEnd()
            ->orGroupStart()->where('from_id', $other['id'])->where('to_id', $t['id'])->groupEnd()
            ->countAllResults();
        if ($exists) {
            $this->toast(lang('Tickets.toast.linkExists', [$other['code']]), 'warn');

            return redirect()->to('/app/tickets/' . $code);
        }

        $this->db->table('ticket_links')->insert([
            'from_id'    => (int) $t['id'], 'to_id' => (int) $other['id'], 'kind' => $kind,
            'created_by' => (int) $this->me['id'], 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->addSystemNote((int) $t['id'], 'Linked as ' . $kind . ' to ' . $other['code'] . ' by ' . $this->me['name']);
        $this->addSystemNote((int) $other['id'], 'Linked from ' . $t['code'] . ' (' . $kind . ') by ' . $this->me['name']);
        $this->toast(lang('Tickets.toast.linked', [$other['code']]));

        return redirect()->to('/app/tickets/' . $code);
    }

    public function unlinkTicket(string $code, int $linkId)
    {
        $t = $this->ticketScoped($code);
        if ($t) {
            $link = $this->db->table('ticket_links')->where('id', $linkId)
                ->groupStart()->where('from_id', $t['id'])->orWhere('to_id', $t['id'])->groupEnd()
                ->get()->getRowArray();
            if ($link) {
                $otherId = (int) $link['from_id'] === (int) $t['id'] ? (int) $link['to_id'] : (int) $link['from_id'];
                $other   = $this->db->table('tickets')->select('code')->where('id', $otherId)->get()->getRowArray();
                $this->db->table('ticket_links')->where('id', $linkId)->delete();
                $this->addSystemNote((int) $t['id'], 'Link to ' . ($other['code'] ?? '?') . ' removed by ' . $this->me['name']);
                if ($other) {
                    $this->addSystemNote($otherId, 'Link to ' . $t['code'] . ' removed by ' . $this->me['name']);
                }
            }
            $this->toast(lang('Tickets.toast.linkRemoved'));
        }

        return redirect()->to('/app/tickets/' . $code);
    }

    public function addTask(string $code)
    {
        $t     = $this->ticketScoped($code);
        $title = trim((string) $this->request->getPost('title'));
        if ($t && $title !== '') {
            $owner   = $this->request->getPost('owner_id');
            $ownerId = $owner !== '' && $owner !== null ? (int) $owner : null;
            $this->db->table('ticket_tasks')->insert([
                'ticket_id' => $t['id'], 'title' => mb_substr($title, 0, 255), 'done' => 0,
                'owner_id'  => $ownerId,
            ]);
            $this->addSystemNote((int) $t['id'], 'Task added: ' . $title . ($ownerId ? ' (owner ' . ($this->userById($ownerId)['name'] ?? '?') . ')' : ''));
            if ($ownerId) {
                $this->notifyUsers([$ownerId], 'task', 'Task on ' . $t['code'] . ': ' . $title, site_url('app/tickets/' . $t['code']), (int) $t['id'], $t['subject']);
            }
            $this->toast(lang('Tickets.toast.taskAdded'));
        } elseif ($t) {
            $this->toast(lang('Tickets.toast.taskNameMissing'), 'warn');
        }

        return redirect()->to('/app/tickets/' . $code);
    }

    public function toggleTask(string $code, int $taskId)
    {
        $t = $this->ticketScoped($code);
        if ($t) {
            $task = $this->db->table('ticket_tasks')->where('id', $taskId)->where('ticket_id', $t['id'])->get()->getRowArray();
            if ($task) {
                $done = (int) ! $task['done'];
                $this->db->table('ticket_tasks')->where('id', $taskId)->update(['done' => $done]);
                $this->addSystemNote((int) $t['id'], 'Task ' . ($done ? 'completed' : 'reopened') . ': ' . $task['title']);
            }
        }

        return redirect()->to('/app/tickets/' . $code);
    }

    public function deleteTask(string $code, int $taskId)
    {
        $t = $this->ticketScoped($code);
        if ($t) {
            $task = $this->db->table('ticket_tasks')->where('id', $taskId)->where('ticket_id', $t['id'])->get()->getRowArray();
            if ($task) {
                $this->db->table('ticket_tasks')->where('id', $taskId)->delete();
                $this->addSystemNote((int) $t['id'], 'Task removed: ' . $task['title']);
                $this->toast(lang('Tickets.toast.taskRemoved'));
            }
        }

        return redirect()->to('/app/tickets/' . $code);
    }

    /**
     * Tags are lowercase, single tokens; the same normalisation on add and remove.
     */
    private static function tagFromPost(?string $raw): string
    {
        return preg_replace('/\s+/', '-', strtolower(trim((string) $raw)));
    }

    public function addTag(string $code)
    {
        $t   = $this->ticketScoped($code);
        $tag = self::tagFromPost($this->request->getPost('tag'));
        if ($t && $tag !== '') {
            $tags = json_decode($t['tags'] ?? '[]', true) ?: [];
            if (! in_array($tag, $tags, true)) {
                $tags[] = $tag;
                $this->db->table('tickets')->where('id', $t['id'])->update(['tags' => json_encode($tags), 'updated_at' => date('Y-m-d H:i:s')]);
                $this->addSystemNote((int) $t['id'], 'Tag "' . $tag . '" added by ' . $this->me['name']);
                $this->fireUpdated((int) $t['id']);
            }
            $this->toast(lang('Tickets.toast.tagAdded'));
        }

        return redirect()->to('/app/tickets/' . $code);
    }

    public function removeTag(string $code)
    {
        $t   = $this->ticketScoped($code);
        $tag = self::tagFromPost($this->request->getPost('tag'));
        if ($t && $tag !== '') {
            $tags = json_decode($t['tags'] ?? '[]', true) ?: [];
            $kept = array_values(array_filter($tags, static fn ($x) => $x !== $tag));
            if (count($kept) !== count($tags)) {
                $this->db->table('tickets')->where('id', $t['id'])->update(['tags' => json_encode($kept), 'updated_at' => date('Y-m-d H:i:s')]);
                $this->addSystemNote((int) $t['id'], 'Tag "' . $tag . '" removed by ' . $this->me['name']);
                $this->fireUpdated((int) $t['id']);
                $this->toast(lang('Tickets.toast.tagRemoved'));
            } else {
                $this->toast(lang('Tickets.toast.tagMissing'), 'warn');
            }
        }

        return redirect()->to('/app/tickets/' . $code);
    }

    public function linkAsset(string $code)
    {
        $t       = $this->ticketScoped($code);
        $assetId = (int) $this->request->getPost('asset_id');
        if ($t && $assetId) {
            $asset  = $this->db->table('assets')->where('id', $assetId)->get()->getRowArray();
            $exists = $this->db->table('ticket_assets')->where('ticket_id', $t['id'])->where('asset_id', $assetId)->countAllResults();
            if ($asset && ! $exists) {
                $this->db->table('ticket_assets')->insert(['ticket_id' => $t['id'], 'asset_id' => $assetId]);
                $this->addSystemNote((int) $t['id'], 'Asset linked: ' . $asset['name'] . ' (' . $asset['tag'] . ') by ' . $this->me['name']);
            }
            $this->toast(lang($asset ? 'Tickets.toast.assetLinked' : 'Tickets.toast.assetGone'), $asset ? 'ok' : 'warn');
        }

        return redirect()->to('/app/tickets/' . $code);
    }

    public function bulk()
    {
        $ids    = array_map('intval', (array) $this->request->getPost('ids'));
        $action = (string) $this->request->getPost('action');
        $value  = (string) $this->request->getPost('value');
        if ($ids) {
            // Enforce group scope on the posted ids.
            $rows = $this->scopeWhere($this->db->table('tickets')->whereIn('id', $ids))->get()->getResultArray();
            $ids  = array_map(static fn ($t) => (int) $t['id'], $rows);
        }
        if (! $ids) {
            $this->toast(lang('Tickets.toast.nothingSelected'), 'warn');

            return redirect()->back();
        }
        $now = date('Y-m-d H:i:s');

        switch ($action) {
            case 'assign':
                $agentId = $value !== '' ? (int) $value : null;
                if (! $this->canAssignTo($agentId)) {
                    $this->toast(lang('Tickets.toast.cannotAssignTickets'), 'warn');
                    break;
                }
                $this->db->transStart();
                $assignRows = $this->db->query('SELECT * FROM tickets WHERE id IN ?  FOR UPDATE', [$ids])->getResultArray();
                $this->db->table('tickets')->whereIn('id', $ids)->update(['agent_id' => $agentId, 'updated_at' => $now]);
                $name = $agentId ? ($this->userById($agentId)['name'] ?? '?') : null;

                foreach ($assignRows as $row) {
                    $this->addSystemNote((int) $row['id'], $name ? 'Assigned to ' . $name : 'Unassigned');
                }
                $this->db->transComplete();

                foreach ($assignRows as $row) {
                    if ($agentId && $agentId !== (int) $this->me['id']) {
                        $this->notify('Ticket assigned', array_merge($row, ['agent_id' => $agentId]));
                        $this->notifyUsers([$agentId], 'assigned', $row['code'] . ' assigned to you by ' . $this->me['name'], site_url('app/tickets/' . $row['code']), (int) $row['id'], $row['subject']);
                    }
                }
                $this->fireUpdated($ids);
                $this->toast(lang('Tickets.toast.bulkUpdated', [count($ids)]));
                break;

            case 'group':
                $groupId = (int) $value;
                if (! $this->canUseGroup($groupId)) {
                    $this->toast(lang('Tickets.toast.cannotMoveTickets'), 'warn');
                    break;
                }
                $g = $this->db->table('groups')->where('id', $groupId)->get()->getRowArray();
                $this->db->transStart();
                $this->db->table('tickets')->whereIn('id', $ids)->update(['group_id' => $groupId, 'updated_at' => $now]);

                foreach ($ids as $id) {
                    $this->addSystemNote($id, 'Moved to ' . ($g['name'] ?? '?'));
                }
                $this->db->transComplete();
                $this->fireUpdated($ids);
                $this->toast(lang('Tickets.toast.bulkMoved', ['n' => count($ids), 'group' => $g['name'] ?? '?']));
                break;

            case 'status':
                if (! isset(TH_STATUS[$value])) {
                    $this->toast(lang('Tickets.toast.invalid.status'), 'warn');
                    break;
                }
                $this->db->transStart();
                $statusRows = $this->db->query('SELECT * FROM tickets WHERE id IN ? FOR UPDATE', [$ids])->getResultArray();
                $resolved   = [];
                // Per row rather than one bulk statement: the reopen counter, the
                // stop-the-clock accounting and resolved_at all depend on where
                // each ticket was.
                $heldBack = 0;

                foreach ($statusRows as $row) {
                    if ($this->approvalBlocksStatus((int) $row['id'], $value) || $this->rejectedBlocksStatus($row, $value)) {
                        $heldBack++;

                        continue;
                    }
                    $upd = ['status' => $value, 'updated_at' => $now] + $this->resolvedAtFor($row, $value, $now);
                    $this->db->table('tickets')->where('id', $row['id'])->update(th_status_change($row, $upd));
                    $this->addSystemNote((int) $row['id'], 'Status changed to ' . $value);
                    if ($value === 'Resolved') {
                        $resolved[] = array_merge($row, $upd);
                    }
                }
                $this->db->transComplete();

                foreach ($resolved as $row) {
                    $this->notify('Status → Resolved', $row);
                }
                $this->fireUpdated($ids);
                $this->toast($heldBack
                    ? lang('Tickets.toast.bulkUpdatedHeld', ['n' => count($ids) - $heldBack, 'held' => $heldBack])
                    : lang('Tickets.toast.bulkUpdated', [count($ids)]), $heldBack ? 'warn' : 'ok');
                break;

            case 'priority':
                if (! isset(TH_PRIORITY[$value])) {
                    $this->toast(lang('Tickets.toast.invalid.priority'), 'warn');
                    break;
                }
                $this->db->transStart();
                $this->db->table('tickets')->whereIn('id', $ids)->update(['priority' => $value, 'updated_at' => $now]);

                foreach ($ids as $id) {
                    $this->addSystemNote($id, 'Priority set to ' . $value);
                }
                $this->db->transComplete();
                $this->fireUpdated($ids);
                $this->toast(lang('Tickets.toast.bulkUpdated', [count($ids)]));
                break;

            case 'merge':
                if (count($ids) < 2) {
                    $this->toast(lang('Tickets.toast.mergeNeedTwo'), 'warn');
                    break;
                }
                $targetId = array_shift($ids);
                $target   = $this->db->table('tickets')->where('id', $targetId)->get()->getRowArray();
                if (! $target) {
                    $this->toast(lang('Tickets.toast.mergeTargetGone'), 'warn');
                    break;
                }
                // Read the codes while the rows still exist — the audit line is
                // the only place they survive the merge.
                $mergedCodes = array_column($this->db->table('tickets')->whereIn('id', $ids)->get()->getResultArray(), 'code');
                $this->db->transStart();
                $cross = 0;

                foreach ($ids as $srcId) {
                    $cross += $this->mergeInto((int) $srcId, $target) ? 1 : 0;
                }
                Audit::log('ticket.merged', implode(', ', $mergedCodes) . ' → ' . $target['code']);
                $this->addSystemNote((int) $targetId, 'Merged ' . implode(', ', $mergedCodes) . ' into this ticket by ' . $this->me['name']);
                $this->db->transComplete();
                $this->toast($cross
                    ? lang('Tickets.toast.bulkMergedCross', ['code' => $target['code'], 'n' => $cross])
                    : lang('Tickets.toast.bulkMerged', ['code' => $target['code']]));

                return redirect()->to('/app/tickets/' . $target['code']);

            case 'delete':
                $this->deleteTicketRows($ids);
                $this->toast(lang('Tickets.toast.bulkDeleted', [count($ids)]), 'bad');
                break;
        }

        return redirect()->back();
    }

    // ---------- Markdown editor + canned responses ----------

    /**
     * POST app/tickets/preview — rendered HTML for the editor's Preview tab.
     */
    public function preview()
    {
        return $this->markdownPreview();
    }

    /**
     * POST app/tickets/(code)/inline-image — a pasted/dropped image, as JSON {url}.
     */
    public function inlineImage(string $code)
    {
        $t = $this->ticketByCode($code);
        if (! $t || ! $this->canSeeTicket($t)) {
            return $this->editorJson(['error' => lang('Tickets.error.notFound')], 404);
        }
        [$name, $err] = $this->storeInlineImage($t);
        if ($err) {
            return $this->editorJson(['error' => $err], 422);
        }

        return $this->editorJson(['url' => '/files/' . $name, 'name' => $name]);
    }

    /**
     * GET app/canned.json — responses this agent may insert, for the picker.
     */
    public function cannedJson()
    {
        $me   = (int) $this->me['id'];
        $rows = array_map(static fn ($c) => [
            'id'    => (int) $c['id'], 'title' => $c['title'], 'body' => $c['body'],
            'scope' => $c['scope'] ?? 'global', 'shortcut' => $c['shortcut'] ?? null,
            'mine'  => ($c['scope'] ?? '') === 'personal' && (int) ($c['owner_id'] ?? 0) === $me,
        ], $this->cannedResponses());

        return $this->response->setHeader('Cache-Control', 'no-store')->setJSON(['responses' => $rows]);
    }

    /**
     * POST app/canned — "Save as response": a personal canned response from the reply box.
     */
    public function cannedCreate()
    {
        $title = trim((string) $this->request->getPost('title'));
        $body  = trim((string) $this->request->getPost('body'));
        if ($title === '' || $body === '') {
            $this->toast(lang('Tickets.toast.cannedMissing'), 'warn');

            return redirect()->back();
        }
        if (! $this->db->fieldExists('scope', 'canned_responses')) {
            $this->toast(lang('Tickets.toast.cannedMigration'), 'warn');

            return redirect()->back();
        }
        $shortcut = strtolower(trim((string) $this->request->getPost('shortcut'), " /\t"));
        $shortcut = preg_replace('/[^a-z0-9_-]+/', '-', $shortcut) ?: null;
        $now      = date('Y-m-d H:i:s');
        $this->db->table('canned_responses')->insert([
            'title'      => mb_substr($title, 0, 80), 'body' => $body, 'scope' => 'personal',
            'owner_id'   => (int) $this->me['id'], 'group_id' => null,
            'shortcut'   => $shortcut ? mb_substr($shortcut, 0, 40) : null,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->toast(lang('Tickets.toast.cannedSaved'));

        return redirect()->back();
    }

    /**
     * POST app/canned/(id)/delete — own personal responses only.
     */
    public function cannedDelete(int $id)
    {
        if ($this->db->fieldExists('scope', 'canned_responses')) {
            $this->db->table('canned_responses')->where('id', $id)->where('scope', 'personal')->where('owner_id', (int) $this->me['id'])->delete();
            $ok = $this->db->affectedRows() > 0;
            $this->toast(lang($ok ? 'Tickets.toast.cannedRemoved' : 'Tickets.toast.cannedNotYours'), $ok ? 'ok' : 'warn');
        }

        return redirect()->back();
    }

    /**
     * POST app/tickets/(code)/save-template — turn this ticket into a reusable template (Supervisor+).
     */
    public function saveAsTemplate(string $code)
    {
        $t = $this->ticketScoped($code);
        if (! $t) {
            return redirect()->to('/app/tickets');
        }
        if (! in_array($this->me['role'] ?? '', ['Administrator', 'Supervisor'], true)) {
            $this->toast(lang('Tickets.toast.templateRole'), 'warn');

            return redirect()->to('/app/tickets/' . $code);
        }
        if (! $this->db->tableExists('ticket_templates')) {
            $this->toast(lang('Tickets.toast.templateMigration'), 'warn');

            return redirect()->to('/app/tickets/' . $code);
        }
        $name  = trim((string) $this->request->getPost('name')) ?: $t['subject'];
        $desc  = $this->db->table('ticket_messages')->where('ticket_id', $t['id'])->where('kind', 'description')->orderBy('id')->get()->getRowArray();
        $tasks = array_column($this->db->table('ticket_tasks')->where('ticket_id', $t['id'])->orderBy('id')->get()->getResultArray(), 'title');
        $now   = date('Y-m-d H:i:s');
        $this->db->table('ticket_templates')->insert([
            'name'       => mb_substr($name, 0, 100), 'subject' => $t['subject'],
            'body'       => $desc['body'] ?? '', 'type' => $t['type'], 'priority' => $t['priority'], 'category' => $t['category'],
            'group_id'   => $t['group_id'] ?: null, 'agent_id' => $t['agent_id'] ?: null,
            'tasks'      => json_encode(array_values($tasks)), 'custom' => null,
            'created_by' => (int) $this->me['id'], 'created_at' => $now, 'updated_at' => $now,
        ]);
        Audit::log('template.created', $name . ' (from ' . $code . ')');
        $this->toast(lang('Tickets.toast.templateSaved', ['name' => $name]));

        return redirect()->to('/app/tickets/' . $code);
    }
}
