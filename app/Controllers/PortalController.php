<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Enums\TicketStatus;
use App\Libraries\TicketAccess;
use App\Libraries\TicketCc;
use App\Libraries\TicketIntake;
use App\Libraries\TicketTransitions;
use App\Libraries\TicketValues;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;

class PortalController extends CatalogController
{
    private function portalShared(): array
    {
        $open = $this->db->table('tickets')
            ->where('requester_id', $this->me['id'])
            ->whereIn('status', TH_OPEN_STATES)
            ->countAllResults();

        return ['me' => $this->me, 'portalOpenCount' => $open, 'users' => $this->users()];
    }

    private function myTicketByCode(string $code): ?array
    {
        $t = $this->ticketByCode($code);
        if (! $t) {
            return null;
        }
        // Your own ticket, or a colleague's when your organization shares
        // tickets: the one requester rule (checked fresh on every request).
        if (TicketAccess::requesterCanSee($this->me, $t)) {
            return $t;
        }
        // Agents viewing someone else's ticket are held to the same group scope
        // as the workspace — the portal must not be a way around it.
        if ($this->isAgentRole() && $this->canSeeTicket($t)) {
            return $t;
        }

        return null;
    }

    /**
     * Seeing a colleague's ticket through the organization option: they may
     * read and reply, but rating and reopening belong to the person who raised it.
     */
    private function viewingAsColleague(array $t): bool
    {
        return ! TicketAccess::isRequester($this->me, $t) && ! $this->isAgentRole();
    }

    public function home(): string
    {
        $mine = $this->db->table('tickets')->where('requester_id', $this->me['id'])
            ->whereIn('status', TH_OPEN_STATES)->orderBy('updated_at', 'DESC')->get()->getResultArray();
        $popular = $this->db->table('articles')->where('status', 'Published')->orderBy('views', 'DESC')->limit(4)->get()->getResultArray();
        // Expired notices drop off on their own; a missing expiry means "until removed".
        $announcements = $this->db->table('announcements')
            ->groupStart()->where('expires_at', null)->orWhere('expires_at >', date('Y-m-d H:i:s'))->groupEnd()
            ->orderBy('created_at', 'DESC')->limit(2)->get()->getResultArray();

        return view('portal/home', $this->portalShared() + [
            'title' => lang('Nav.portal.home'), 'pnav' => 'home',
            'mine'  => $mine, 'popular' => $popular, 'announcements' => $announcements,
        ]);
    }

    public function catalog(): string
    {
        return view('portal/catalog', $this->portalShared() + [
            'title' => lang('Portal.catalog.title'), 'pnav' => 'catalog',
            'items' => $this->db->table('catalog_items')->orderBy('id')->get()->getResultArray(),
            'cat'   => (string) ($this->request->getGet('cat') ?: 'All'),
        ]);
    }

    public function requestItem(int $id): RedirectResponse
    {
        $item = $this->db->table('catalog_items')->where('id', $id)->get()->getRowArray();
        if (! $item) {
            return redirect()->to('/portal/catalog');
        }
        $t = $this->submitCatalogRequest($item, (int) $this->me['id']);
        if (! $t) {
            return redirect()->to('/portal/catalog');
        }
        $this->toast(lang('Portal.toast.requestSent', [$t['code']]));

        return redirect()->to('/portal/tickets/' . $t['code']);
    }

    public function kb(): string
    {
        return view('portal/kb', $this->portalShared() + [
            'title'    => lang('Portal.kb.title'), 'pnav' => 'kb',
            'articles' => $this->db->table('articles')->where('status', 'Published')->orderBy('views', 'DESC')->get()->getResultArray(),
            'cat'      => (string) ($this->request->getGet('cat') ?: 'All'),
        ]);
    }

    public function article(int $id): RedirectResponse|string
    {
        $a = $this->db->table('articles')->where('id', $id)->where('status', 'Published')->get()->getRowArray();
        if (! $a) {
            $this->toast(lang('Portal.toast.articleNotFound'), 'warn');

            return redirect()->to('/portal/kb');
        }
        $this->db->table('articles')->where('id', $id)->update(['views' => (int) $a['views'] + 1]);

        return view('portal/article', $this->portalShared() + [
            'title' => $a['title'], 'pnav' => 'kb', 'a' => $a,
        ]);
    }

    public function vote(int $id): RedirectResponse
    {
        // Portal users may only vote on published articles — otherwise the
        // differing toast confirms which draft ids exist.
        if (! $this->isAgentRole()
            && ! $this->db->table('articles')->where('id', $id)->where('status', 'Published')->countAllResults()) {
            $this->toast(lang('Portal.toast.articleGone'), 'warn');

            return redirect()->back();
        }
        $this->toast($this->recordVote($id, (string) $this->request->getPost('vote')));

        return redirect()->back();
    }

    public function newTicket(): string
    {
        return view('portal/new', $this->portalShared() + [
            // 'new' is not a nav section, so no portal tab is highlighted on this page.
            'title'        => lang('Portal.new.title'), 'pnav' => 'new',
            'customFields' => $this->db->table('ticket_fields')->where('portal', 1)->orderBy('id')->get()->getResultArray(),
            // The requester's own assigned devices, offered for an "Affected asset" lookup field.
            'myAssets' => $this->db->table('assets')->select('id, tag, name, type, model')
                ->where('user_id', (int) $this->me['id'])->where('status !=', 'Retired')
                ->orderBy('name')->get()->getResultArray(),
        ]);
    }

    public function submitTicket(): RedirectResponse
    {
        $p = $this->request->getPost();
        if (empty($p['subject']) || empty($p['body'])) {
            $this->toast(lang('Portal.toast.needSubject'), 'warn');

            return redirect()->back();
        }
        if (TicketIntake::bodyTooLong((string) $p['body'])) {
            $this->toast(lang('Common.upload.bodyTooLong'), 'warn');

            return redirect()->back()->withInput();
        }

        // Enforce required portal custom fields.
        foreach ($this->db->table('ticket_fields')->where('portal', 1)->where('required', 1)->get()->getResultArray() as $f) {
            if ($f['type'] !== 'Checkbox' && trim((string) $this->request->getPost('cf_' . $f['id'])) === '') {
                $this->toast(lang('Portal.toast.fieldRequired', [$f['label']]), 'warn');

                return redirect()->back()->withInput();
            }
        }
        $t = $this->createTicket([
            'subject'      => $p['subject'], 'body' => $p['body'],
            'requester_id' => (int) $this->me['id'],
            // Optional selects: a request without them must not error, just default.
            'priority'    => in_array($p['priority'] ?? '', TicketValues::allowed('priority'), true) ? $p['priority'] : TicketValues::DEFAULTS['priority'],
            'category'    => in_array($p['category'] ?? '', TicketValues::allowed('category'), true) ? $p['category'] : TicketValues::defaultCategory(),
            'type'        => 'Incident', 'source' => 'Portal',
            'attachments' => $this->storeUploads(),
        ]);
        $this->saveCustomFields((int) $t['id'], 'portal');
        $this->toast(lang('Portal.toast.raised', [$t['code']]));

        return redirect()->to('/portal/tickets/' . $t['code']);
    }

    public function myTickets(): string
    {
        // "My organization" is offered only while the organization shares
        // tickets; asking for it otherwise quietly falls back to "Mine".
        $orgAvailable = TicketAccess::sharedOrgId($this->me) > 0;
        $scope        = $orgAvailable && $this->request->getGet('scope') === 'org' ? 'org' : 'mine';
        $all          = TicketAccess::scope($this->db->table('tickets'), $this->me, '', $scope === 'org' ? TicketAccess::ALL : TicketAccess::MINE)
            ->orderBy('updated_at', 'DESC')->get()->getResultArray();
        $open = array_values(array_filter($all, 'th_is_open'));
        $done = array_values(array_filter($all, static fn ($t) => ! th_is_open($t)));

        return view('portal/mytickets', $this->portalShared() + [
            'title' => lang('Portal.mytickets.title'), 'pnav' => 'mytickets',
            'open'  => $open, 'done' => $done,
            'tab'   => $this->request->getGet('tab') === 'closed' ? 'closed' : 'open',
            'scope' => $scope, 'orgAvailable' => $orgAvailable,
        ]);
    }

    public function ticket(string $code): RedirectResponse|string
    {
        $t = $this->myTicketByCode($code);
        if (! $t) {
            $this->toast(lang('Portal.toast.ticketNotFound'), 'warn');

            return redirect()->to('/portal/tickets');
        }
        $messages = $this->db->table('ticket_messages')->where('ticket_id', $t['id'])
            ->whereIn('kind', ['description', 'reply', 'system'])->orderBy('created_at')->orderBy('id')->get()->getResultArray();
        // Portal hides private notes and internal system chatter beyond status changes.
        $messages = array_values(array_filter($messages, 'th_requester_visible'));

        return view('portal/ticket', $this->portalShared() + [
            'title'       => $t['code'], 'pnav' => 'mytickets', 't' => $t, 'messages' => $messages,
            'asColleague' => $this->viewingAsColleague($t),
            // Read-only here: only agents change who is copied.
            'ccList'      => TicketCc::emails((int) $t['id']),
            'fieldValues' => $this->db->query(
                'SELECT f.label, v.value FROM ticket_field_values v JOIN ticket_fields f ON f.id = v.field_id WHERE v.ticket_id = ? AND f.portal = 1 ORDER BY f.id',
                [(int) $t['id']],
            )->getResultArray(),
        ]);
    }

    public function reply(string $code): RedirectResponse
    {
        $t    = $this->myTicketByCode($code);
        $body = trim((string) $this->request->getPost('body'));
        if (! $t) {
            return redirect()->to('/portal/tickets');
        }
        // Finished tickets can only be reopened by the requester inside the
        // admin's reopen window (and never a rejected request) — enforced here,
        // not just by hiding the form. A colleague (organization sharing) may
        // reply to an open ticket but never reopen someone else's.
        if (! th_is_open($t) && ($this->viewingAsColleague($t) || ! TicketIntake::requesterCanReopen($t))) {
            $this->toast(lang('Portal.toast.closed', [$t['code']]), 'warn');

            return redirect()->to('/portal/tickets/' . $code);
        }
        if (TicketIntake::bodyTooLong($body)) {
            $this->toast(lang('Common.upload.bodyTooLong'), 'warn');

            return redirect()->back()->withInput();
        }
        $atts = $this->storeUploads();
        if ($body === '' && ! $atts) {
            $this->toast(lang('Portal.toast.writeFirst'), 'warn');

            return redirect()->back();
        }
        if ($body === '') {
            $body = '(attachment)';
        }
        $now = date('Y-m-d H:i:s');
        $row = [
            'ticket_id' => $t['id'], 'kind' => 'reply', 'user_id' => $this->me['id'],
            'body'      => $body, 'attachments' => json_encode($atts), 'created_at' => $now,
            'format'    => 'markdown',
        ];
        $this->db->table('ticket_messages')->insert($row);
        // A reply answers what we were waiting on (Pending), or reopens a
        // finished ticket (allowed above); either way it is Open again.
        $to    = $t['status'] === TicketStatus::Pending->value || ! th_is_open($t) ? TicketStatus::Open->value : $t['status'];
        $fresh = (new TicketTransitions())->change($t, $to, (int) $this->me['id'], [
            'set'    => ['updated_at' => $now], 'now' => $now, 'guard' => false, 'note' => false,
            'notify' => false, 'automations' => false,
        ])['ticket'];
        if ($this->viewingAsColleague($t)) {
            $this->notifyRequesterOfReply($fresh, $body);
        }
        $this->fireUpdated((int) $t['id']);
        $this->toast(lang('Portal.toast.replySent'));

        return redirect()->to('/portal/tickets/' . $code);
    }

    public function rate(string $code): RedirectResponse
    {
        $t       = $this->myTicketByCode($code);
        $score   = (int) $this->request->getPost('score');
        $comment = trim((string) $this->request->getPost('comment'));

        // The rating is the requester's own say: not a colleague who can see
        // the ticket through organization sharing, and not an agent looking
        // at it through the portal.
        if ($t && ! TicketAccess::isRequester($this->me, $t)) {
            $this->toast(lang('Portal.toast.rateOwnOnly'), 'warn');

            return redirect()->to('/portal/tickets/' . $code);
        }

        // A second pass carries only the comment: the stars are recorded first,
        // then a low score is asked why. Same rules as the emailed link: one
        // comment, within seven days of the rating, never overwritten.
        if ($t && $comment !== '' && $t['csat_score'] !== null) {
            if ($this->canComment($t)) {
                $this->db->table('tickets')->where('id', $t['id'])->where('csat_comment', null)
                    ->update(['csat_comment' => mb_substr($comment, 0, 2000)]);
                $this->toast(lang('Portal.csat.commentThanks'));
            } else {
                $this->toast(lang('Portal.rate.alreadyRated'), 'warn');
            }

            return redirect()->to('/portal/tickets/' . $code);
        }

        // A score is given once: the first one stands, as on the emailed link.
        if ($t && $score >= 1 && $score <= 5 && ! th_is_open($t)) {
            $this->db->table('tickets')->where('id', $t['id'])->where('csat_score', null)
                ->update(['csat_score' => $score, 'csat_comment' => null, 'csat_rated_at' => date('Y-m-d H:i:s')]);
            if ($this->db->affectedRows() > 0) {
                $this->toast(lang($score <= 3 ? 'Portal.csat.thanksLow' : 'Portal.csat.thanks'));
            } else {
                $this->toast(lang('Portal.rate.alreadyRated'), 'warn');
            }
        }

        return redirect()->to('/portal/tickets/' . $code);
    }

    /**
     * Article suggestions while a requester types — same scorer, portal links.
     */
    public function kbSuggest(): ResponseInterface|string
    {
        return $this->kbSuggestions((string) $this->request->getGet('q'), 'portal/kb/');
    }

    /**
     * HTML fragment for the portal home live search.
     */
    public function search(): ResponseInterface|string
    {
        $raw  = trim((string) $this->request->getGet('q'));
        $q    = mb_strtolower($raw);
        $page = ! $this->request->isAJAX();   // the form submitted without JavaScript
        if ($q === '') {
            return $page ? redirect()->to('/portal') : $this->response->setBody('');
        }
        $arts = array_values(array_filter(
            $this->db->table('articles')->where('status', 'Published')->get()->getResultArray(),
            static fn ($a) => str_contains(mb_strtolower($a['title'] . $a['category'] . ($a['tags'] ?? '')), $q),
        ));
        $items = array_values(array_filter(
            $this->db->table('catalog_items')->get()->getResultArray(),
            static fn ($c) => str_contains(mb_strtolower($c['name'] . $c['category'] . $c['description']), $q),
        ));

        // Tickets this person may see: their own, plus their organization's when shared.
        $tickets = TicketAccess::scope($this->db->table('tickets'), $this->me)
            ->groupStart()->like('code', th_like($q))->orLike('subject', th_like($q))->groupEnd()
            ->orderBy('updated_at', 'DESC')->limit(3)->get()->getResultArray();

        $results = [
            'arts' => array_slice($arts, 0, 4), 'items' => array_slice($items, 0, 3), 'q' => $raw, 'tickets' => $tickets,
        ];
        if ($page) {
            return view('portal/search', $this->portalShared() + $results + [
                'title' => lang('Portal.search.title'), 'pnav' => 'home',
            ]);
        }

        return view('portal/_search_results', $results);
    }

    // ---------- Markdown editor (portal reply box) ----------

    public function preview(): ResponseInterface
    {
        return $this->markdownPreview();
    }

    public function inlineImage(string $code): ResponseInterface
    {
        $t = $this->myTicketByCode($code);
        if (! $t) {
            return $this->editorJson(['error' => lang('Portal.toast.ticketMissing')], 404);
        }
        [$name, $err] = $this->storeInlineImage($t);
        if ($err) {
            return $this->editorJson(['error' => $err], 422);
        }

        return $this->editorJson(['url' => '/files/' . $name, 'name' => $name]);
    }

    // ---------- CSAT from the resolution email (no sign-in) ----------

    /**
     * The ticket behind a rating token, or null when the token is unknown.
     */
    private function ticketByCsatToken(string $token): ?array
    {
        if (! preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }

        return $this->db->table('tickets')->where('csat_token', $token)->get()->getRowArray();
    }

    /**
     * Render the standalone rating page.
     */
    private function ratePage(array $vars): string
    {
        if (($vars['state'] ?? '') === 'invalid') {
            $this->response->setStatusCode(404);
        }

        return view('portal/rate', $vars + ['title' => lang('Portal.rate.title')]);
    }

    /**
     * GET portal/rate/(token)/(score) from the rating email: show the score picker with the tapped score
     * highlighted, but record nothing. Mail security scanners (Safe Links,
     * Mimecast, …) open every link in a message, so a GET that saved a score
     * would let the scanner "vote" before the person ever saw the email.
     */
    public function rateByToken(string $token, int $score): string
    {
        $t = $this->ticketByCsatToken($token);
        if (! $t) {
            return $this->ratePage(['state' => 'invalid', 't' => null, 'token' => $token]);
        }
        if (th_is_open($t)) {
            return $this->ratePage(['state' => 'open', 't' => $t, 'token' => $token]);
        }
        if ($t['csat_score'] !== null) {
            return $this->ratePage(['state' => 'rated', 't' => $t, 'token' => $token, 'canComment' => $this->canComment($t)]);
        }

        return $this->ratePage(['state' => 'pick', 't' => $t, 'token' => $token, 'preselect' => ($score >= 1 && $score <= 5) ? $score : 0]);
    }

    /**
     * POST from the picker: the one place a score is actually recorded.
     */
    public function rateSubmit(string $token): string
    {
        $score = (int) $this->request->getPost('score');
        $t     = $this->ticketByCsatToken($token);
        if (! $t) {
            return $this->ratePage(['state' => 'invalid', 't' => null, 'token' => $token]);
        }
        if (th_is_open($t)) {
            return $this->ratePage(['state' => 'open', 't' => $t, 'token' => $token]);
        }
        if ($t['csat_score'] !== null) {
            return $this->ratePage(['state' => 'rated', 't' => $t, 'token' => $token, 'canComment' => $this->canComment($t)]);
        }
        if ($score < 1 || $score > 5) {
            return $this->ratePage(['state' => 'pick', 't' => $t, 'token' => $token]);
        }
        $this->db->table('tickets')->where('id', $t['id'])->where('csat_score', null)->update([
            'csat_score' => $score, 'csat_comment' => null, 'csat_rated_at' => date('Y-m-d H:i:s'),
        ]);
        if ($this->db->affectedRows() < 1) {
            // Raced with a second tap: show what stuck.
            $t = $this->ticketByCsatToken($token) ?? $t;

            return $this->ratePage(['state' => 'rated', 't' => $t, 'token' => $token, 'canComment' => $this->canComment($t)]);
        }
        $t['csat_score']    = $score;
        $t['csat_rated_at'] = date('Y-m-d H:i:s');

        try {
            $this->db->table('ticket_messages')->insert([
                'ticket_id' => $t['id'], 'kind' => 'system', 'user_id' => null,
                'body'      => 'Rated ' . $score . '/5 by email', 'attachments' => '[]', 'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (DatabaseException) {
            // cosmetic: the rating itself is stored
        }

        return $this->ratePage(['state' => 'thanks', 't' => $t, 'token' => $token, 'canComment' => true]);
    }

    /**
     * A comment may be added once, within seven days of the rating.
     */
    private function canComment(array $t): bool
    {
        if ($t['csat_score'] === null || ! empty($t['csat_comment'])) {
            return false;
        }
        $at = ! empty($t['csat_rated_at']) ? strtotime($t['csat_rated_at']) : null;

        return $at === null || (time() - $at) <= 7 * 86400;
    }

    /**
     * POST portal/rate/(token) — the optional comment after a rating.
     */
    public function rateComment(string $token): string
    {
        $t = $this->ticketByCsatToken($token);
        if (! $t || $t['csat_score'] === null) {
            return $this->ratePage(['state' => 'invalid', 't' => null, 'token' => $token]);
        }
        $comment = trim((string) $this->request->getPost('comment'));
        if ($comment === '' || ! $this->canComment($t)) {
            return $this->ratePage(['state' => 'rated', 't' => $t, 'token' => $token, 'canComment' => $this->canComment($t)]);
        }
        $this->db->table('tickets')->where('id', $t['id'])->where('csat_comment', null)->update(['csat_comment' => mb_substr($comment, 0, 2000)]);
        $t['csat_comment'] = $comment;

        return $this->ratePage(['state' => 'commented', 't' => $t, 'token' => $token, 'canComment' => false]);
    }
}
