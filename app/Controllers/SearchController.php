<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Enums\Role;
use App\Enums\TicketStatus;
use App\Libraries\NotificationPrefs;
use App\Libraries\Settings;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

class SearchController extends BaseController
{
    /**
     * Settings key holding when this user last cleared the bell ("Mark all read").
     */
    private const SEEN_KEY = 'notif_seen_u';

    /**
     * JSON results for the command palette. Each hit carries a `group` (Tickets,
     * People, Assets, Articles, Pages) and comes back in that order, so the
     * palette can draw headings without re-sorting.
     */
    public function palette(): ResponseInterface
    {
        // ?people=1: the requester list for the new-ticket picker, so it can
        // refresh after someone is added in another tab (same rows as agentShared).
        if ($this->request->getGet('people')) {
            $rows = $this->db->table('users')->select('id, name, dept, email')->where('role', Role::Requester->value)->orderBy('name')->get()->getResultArray();

            return $this->response->setJSON(array_map(static fn ($u) => [
                'id' => (int) $u['id'], 'name' => (string) $u['name'], 'dept' => (string) ($u['dept'] ?? ''), 'email' => (string) ($u['email'] ?? ''),
            ], $rows));
        }

        $q      = mb_strtolower(trim((string) $this->request->getGet('q')));
        $groups = ['Tickets' => [], 'People' => [], 'Assets' => [], 'Articles' => [], 'Pages' => []];

        if ($q) {
            $tickets = $this->scopeWhere($this->db->table('tickets'))
                ->groupStart()->like('code', th_like($q))->orLike('subject', th_like($q))->groupEnd()
                ->orderBy('updated_at', 'DESC')->limit(6)->get()->getResultArray();

            foreach ($tickets as $t) {
                $groups['Tickets'][] = ['label' => $t['subject'], 'meta' => $t['code'] . ' · ' . $t['status'], 'url' => site_url('app/tickets/' . $t['code']), 'icon' => th_icon('inbox', 'w-4 h-4')];
            }

            foreach ($this->db->table('users')->where('role', Role::Requester->value)->like('name', th_like($q))->limit(5)->get()->getResultArray() as $u) {
                $groups['People'][] = ['label' => $u['name'], 'meta' => $u['dept'] . ' · ' . $u['site'], 'url' => site_url('app/tickets?q=' . urlencode($u['name'])), 'icon' => th_icon('user', 'w-4 h-4')];
            }

            foreach ($this->db->table('assets')->get()->getResultArray() as $a) {
                if (count($groups['Assets']) >= 5) {
                    break;
                }
                if (str_contains(mb_strtolower($a['tag'] . $a['name'] . $a['serial']), $q)) {
                    $groups['Assets'][] = ['label' => $a['name'], 'meta' => $a['tag'] . ' · ' . $a['model'], 'url' => site_url('app/assets/' . $a['id']), 'icon' => th_icon('server', 'w-4 h-4')];
                }
            }

            foreach ($this->db->table('articles')->like('title', th_like($q))->limit(5)->get()->getResultArray() as $a) {
                $groups['Articles'][] = ['label' => $a['title'], 'meta' => $a['category'], 'url' => site_url('app/kb/' . $a['id']), 'icon' => th_icon('book', 'w-4 h-4')];
            }
        }

        $pages = [
            ['dashboard', 'Dashboard', 'grid'], ['tickets', 'Tickets', 'inbox'], ['problems', 'Problems', 'warn'],
            ['changes', 'Changes', 'branch'], ['assets', 'Assets', 'server'], ['catalog', 'Service catalog', 'layers'],
            ['kb', 'Knowledge', 'book'], ['reports', 'Reports', 'chart'],
        ];
        if ($this->isAdmin()) {
            $pages[] = ['admin', 'Admin', 'cog'];
        }

        foreach ($pages as [$path, $label, $ic]) {
            if (! $q || str_contains(mb_strtolower($label), $q)) {
                $groups['Pages'][] = ['label' => $label, 'meta' => '', 'url' => site_url('app/' . $path), 'icon' => th_icon($ic, 'w-4 h-4')];
            }
        }

        $hits = [];

        foreach ($groups as $name => $rows) {
            foreach ($rows as $row) {
                $hits[] = $row + ['group' => $name];
            }
        }

        return $this->response->setJSON($hits);
    }

    /**
     * When the user last pressed "Mark all read", for the computed items (SLA
     * breaches, follow-ups, approvals, announcements) that have no row of their
     * own. Stored per user in the settings table as {"at": datetime, "change": id};
     * an item newer than this is shown as unread. Never set = everything is new.
     */
    public static function seenMarker(int $userId): array
    {
        $d = null;

        try {
            $d = json_decode(Settings::get(self::SEEN_KEY . $userId, ''), true);
        } catch (Throwable $e) {
            // settings table unavailable — treat as never seen
        }

        return [
            'at'     => is_array($d) && ! empty($d['at']) ? (string) $d['at'] : '1970-01-01 00:00:00',
            'change' => is_array($d) ? (int) ($d['change'] ?? 0) : 0,
        ];
    }

    /**
     * Latest announcement that has not expired (expiry column may not be migrated).
     *
     * @param mixed $db
     */
    public static function currentAnnouncement($db): ?array
    {
        $now = date('Y-m-d H:i:s');

        try {
            return $db->table('announcements')
                ->groupStart()->where('expires_at', null)->orWhere('expires_at >', $now)->groupEnd()
                ->orderBy('created_at', 'DESC')->limit(1)->get()->getRowArray();
        } catch (Throwable $e) {
            return $db->table('announcements')->orderBy('created_at', 'DESC')->limit(1)->get()->getRowArray();
        }
    }

    /**
     * Server-rendered modal: a requester's ticket history.
     */
    public function requesterHistory(int $id): ResponseInterface|string
    {
        $u = $this->userById($id);
        if (! $u) {
            return $this->response->setStatusCode(404, 'Not found');
        }
        $list = $this->scopeWhere($this->db->table('tickets')->where('requester_id', $id))->orderBy('created_at', 'DESC')->get()->getResultArray();

        return view('agent/_history_modal', ['u' => $u, 'list' => $list]);
    }

    /**
     * Server-rendered modal: notifications. Persisted events for this user
     * (unread first) sit above the computed "what needs you" list.
     */
    public function notifications(): string
    {
        $me = (int) $this->me['id'];
        // Account → Notifications, In-app column: hide what the user switched off
        // (stored rows by kind, computed items by NotificationPrefs::BELL_ITEMS).
        $prefs  = NotificationPrefs::load($me);
        $unread = [];
        $recent = [];

        try {
            $unread = NotificationPrefs::excludeMuted($this->db->table('notifications')->where('user_id', $me)->where('read_at', null), $me)
                ->orderBy('created_at', 'DESC')->limit(30)->get()->getResultArray();
            $recent = NotificationPrefs::excludeMuted($this->db->table('notifications')->where('user_id', $me)->where('read_at IS NOT NULL', null, false), $me)
                ->orderBy('read_at', 'DESC')->limit(5)->get()->getResultArray();
        } catch (Throwable $e) {
            // table not migrated yet
        }

        // Same set as the queue's "Past due" view: open and past the resolution
        // target, paused (waiting on the requester) included. Newest breach first,
        // so the panel can show a single row or a collapsed "N tickets" summary.
        $now          = date('Y-m-d H:i:s');
        $pastDue      = fn () => $this->scopeWhere($this->db->table('tickets')->whereIn('status', TH_OPEN_STATES)->where('res_due <', $now));
        $overdueCount = $overduePaused = 0;
        $overdue      = $mentions = $approvals = [];
        $announcement = null;
        if (NotificationPrefs::inAppAllowed('sla_breach', $prefs)) {
            $overdueCount  = (int) $pastDue()->countAllResults();
            $overduePaused = (int) $pastDue()->where('paused_at IS NOT NULL', null, false)->countAllResults();
            $overdue       = $pastDue()->orderBy('res_due', 'DESC')->limit(3)->get()->getResultArray();
        }
        if (NotificationPrefs::inAppAllowed('follow_up', $prefs)) {
            $mentions = $this->db->table('tickets')->where('agent_id', $me)->where('status', TicketStatus::Pending->value)->orderBy('updated_at', 'DESC')->limit(10)->get()->getResultArray();
        }
        if (NotificationPrefs::inAppAllowed('change_approval', $prefs)) {
            $approvals = $this->db->table('changes')->where('state', 'Awaiting approval')->orderBy('id', 'DESC')->get()->getResultArray();
        }
        if (NotificationPrefs::inAppAllowed('announcement', $prefs)) {
            $announcement = self::currentAnnouncement($this->db);
        }

        return view('agent/_notifications_modal', [
            'unread'   => $unread, 'recent' => $recent,
            'overdue'  => $overdue, 'overdueCount' => $overdueCount, 'overduePaused' => $overduePaused,
            'mentions' => $mentions, 'approvals' => $approvals, 'announcement' => $announcement,
            'seen'     => self::seenMarker($me),
        ]);
    }

    /**
     * POST notifications/read — mark everything read: the stored rows, and the
     * computed items via this user's "seen" marker.
     */
    public function readAllNotifications(): ResponseInterface
    {
        $this->db->table('notifications')->where('user_id', (int) $this->me['id'])->where('read_at', null)
            ->update(['read_at' => date('Y-m-d H:i:s')]);

        try {
            $maxChange = (int) ($this->db->table('changes')->selectMax('id')->get()->getRowArray()['id'] ?? 0);
            Settings::set(self::SEEN_KEY . (int) $this->me['id'], json_encode(['at' => date('Y-m-d H:i:s'), 'change' => $maxChange]));
        } catch (Throwable $e) {
            log_message('error', 'Notifications: could not store the seen marker: {msg}', ['msg' => $e->getMessage()]);
        }
        if ($this->request->isAJAX()) {
            return $this->response->setJSON(['ok' => true]);
        }
        $this->toast(lang('Notifications.toast.allRead'));

        return redirect()->back();
    }

    /**
     * POST notifications/(:num)/read — mark one read, then go where it points.
     */
    public function readNotification(int $id): ResponseInterface
    {
        $n = $this->db->table('notifications')->where('id', $id)->where('user_id', (int) $this->me['id'])->get()->getRowArray();
        if ($n && ! $n['read_at']) {
            $this->db->table('notifications')->where('id', $id)->update(['read_at' => date('Y-m-d H:i:s')]);
        }
        if ($this->request->isAJAX()) {
            return $this->response->setJSON(['ok' => (bool) $n, 'url' => $n['url'] ?? null]);
        }
        // Only follow our own links: the url column is written by this app, but a
        // redirect target still deserves the same-site check.
        $url = (string) ($n['url'] ?? '');
        // Same scheme, host and port as the site, not merely the same text at
        // the start ("https://desk.example.com.evil.test/").
        $site = parse_url(site_url('/'));
        $to   = $url !== '' ? parse_url($url) : false;
        if ($to && isset($to['scheme'], $to['host'])
            && strtolower($to['scheme']) === strtolower($site['scheme'] ?? '') && strtolower($to['host']) === strtolower($site['host'] ?? '')
            && ($to['port'] ?? null) === ($site['port'] ?? null) && ! isset($to['user'])) {
            return redirect()->to($url);
        }

        return redirect()->back();
    }
}
