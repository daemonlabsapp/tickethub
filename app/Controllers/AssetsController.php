<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Enums\Role;
use App\Libraries\Audit;
use App\Libraries\PdqConnect;
use App\Libraries\Settings;
use App\Libraries\TicketValues;
use App\Libraries\UserDirectory;
use App\Models\AssetModel;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;

class AssetsController extends BaseController
{
    /**
     * Deleting kit and bulk-loading the register are supervisory actions.
     */
    private function canManage(): bool
    {
        return Role::isManager($this->me['role'] ?? '');
    }

    public function index(): string
    {
        $q    = mb_strtolower(trim((string) $this->request->getGet('q')));
        $type = (string) $this->request->getGet('type');

        $assets = $this->db->table('assets')->orderBy('id')->get()->getResultArray();
        $users  = $this->users();

        $list = array_values(array_filter($assets, static function ($a) use ($q, $type, $users) {
            if ($type && $a['type'] !== $type) {
                return false;
            }
            if ($q) {
                $holder = $a['user_id'] ? ($users[(int) $a['user_id']]['name'] ?? '') : '';
                $hay    = mb_strtolower($a['tag'] . $a['name'] . $a['model'] . $a['serial'] . $holder);

                return str_contains($hay, $q);
            }

            return true;
        }));

        $types    = array_values(array_unique(array_column($assets, 'type')));
        $expiring = count(array_filter($assets, static fn ($a) => $a['warranty_until'] && strtotime($a['warranty_until']) < time() + 90 * 86400));

        $perPage = 25;
        $total   = count($list);
        $page    = max(1, min((int) ($this->request->getGet('page') ?: 1), max(1, (int) ceil($total / $perPage))));
        $list    = array_slice($list, ($page - 1) * $perPage, $perPage);

        return view('agent/assets', $this->agentShared() + [
            'title'            => lang('Assets.list.title'), 'nav' => 'assets',
            'assets'           => $assets, 'list' => $list, 'types' => $types,
            'expiring'         => $expiring, 'users' => $users,
            'q'                => $this->request->getGet('q'), 'type' => $type,
            'page'             => $page, 'perPage' => $perPage, 'total' => $total,
            'pdqConfigured'    => PdqConnect::configured(),
            'pdqLastSync'      => Settings::get('pdq_last_sync'),
            'pdqLastError'     => Settings::get('pdq_last_error'),
            'assignablePeople' => $this->db->table('users')->select(implode(', ', UserDirectory::COLUMNS))->where('active', 1)->orderBy('name')->get()->getResultArray(),
            'canManage'        => $this->canManage(),
            'importOpen'       => $this->request->getUri()->getSegment(3) === 'import',
        ]);
    }

    /**
     * GET assets/import — the list with the import dialog open.
     */
    public function importForm(): RedirectResponse|string
    {
        if (! $this->canManage()) {
            return $this->denyManage();
        }

        return $this->index();
    }

    private function denyManage(): RedirectResponse
    {
        $this->toast(lang('Assets.toast.forbidden'), 'warn');

        return redirect()->to('/app/assets');
    }

    /**
     * POST assets/import — CSV with headers name,type,model,serial,status,site,holder_email.
     * Rows are matched on a real serial first, then on name; matches are updated,
     * the rest created. Nothing is deleted.
     */
    public function import(): RedirectResponse
    {
        if (! $this->canManage()) {
            return $this->denyManage();
        }
        $file = $this->request->getFile('csv');
        if (! $file || ! $file->isValid()) {
            $this->toast(lang('Assets.toast.chooseCsv'), 'warn');

            return redirect()->to('/app/assets/import');
        }
        if ($file->getSize() > 5 * 1024 * 1024) {
            $this->toast(lang('Assets.toast.tooLarge'), 'warn');

            return redirect()->to('/app/assets/import');
        }
        $fh = fopen($file->getTempName(), 'rb');
        if (! $fh) {
            $this->toast(lang('Assets.toast.unreadable'), 'bad');

            return redirect()->to('/app/assets/import');
        }
        $r = self::importCsv($fh);
        fclose($fh);
        if ($r['error'] !== null) {
            $this->toast($r['error'], 'warn');

            return redirect()->to('/app/assets/import');
        }
        ['created' => $created, 'updated' => $updated, 'skipped' => $skipped, 'problems' => $problems] = $r;

        Audit::log('asset.imported', $created . ' created, ' . $updated . ' updated, ' . $skipped . ' skipped');
        $counts = ['created' => $created, 'updated' => $updated, 'skipped' => $skipped];
        $msg    = lang('Assets.toast.imported', $counts);
        if ($problems) {
            $msg = lang('Assets.toast.importedProblems', $counts + [
                'problems' => implode('; ', array_slice($problems, 0, 3)) . (count($problems) > 3 ? '; ' . lang('Assets.toast.moreProblems', [count($problems) - 3]) : ''),
            ]);
        }
        $this->toast($msg, $skipped || $problems ? 'warn' : 'ok');

        return redirect()->to('/app/assets');
    }

    public function create(): RedirectResponse
    {
        $p = $this->request->getPost();
        if (empty($p['name'])) {
            $this->toast(lang('Assets.toast.nameIt'), 'warn');

            return redirect()->back();
        }

        $assets = new AssetModel();
        $ok     = $assets->insert([
            'tag'            => self::freeTag(), 'name' => AssetModel::fit('name', (string) $p['name']), 'type' => (string) ($p['type'] ?? 'Laptop'),
            'model'          => AssetModel::fit('model', (string) ($p['model'] ?? '')) ?: '—', 'serial' => AssetModel::fit('serial', (string) ($p['serial'] ?? '')) ?: '—',
            'user_id'        => ! empty($p['user_id']) ? (int) $p['user_id'] : null,
            'site'           => AssetModel::fit('site', (string) ($p['site'] ?? '—')), 'status' => ! empty($p['user_id']) ? 'In use' : 'In stock',
            'warranty_until' => date('Y-m-d H:i:s', time() + 365 * 86400), 'os' => '—',
        ]);
        if ($ok === false) {
            $this->toast($assets->firstError(), 'warn');

            return redirect()->back()->withInput();
        }
        $this->toast(lang('Assets.toast.added'));

        return redirect()->to('/app/assets');
    }

    /**
     * An unused AST-#### tag.
     */
    public static function freeTag(): string
    {
        $db = db_connect();

        do {
            $tag = 'AST-' . random_int(1000, 9999);
        } while ($db->table('assets')->where('tag', $tag)->countAllResults());

        return $tag;
    }

    /**
     * The canonical asset record. The modal is a preview of this.
     */
    public function show(int $id): RedirectResponse|string
    {
        $a = $this->db->table('assets')->where('id', $id)->get()->getRowArray();
        if (! $a) {
            $this->toast(lang('Assets.toast.notFound'), 'warn');

            return redirect()->to('/app/assets');
        }

        return view('agent/asset', $this->agentShared() + [
            'title'     => $a['tag'], 'nav' => 'assets',
            'a'         => $a, 'related' => $this->relatedTickets($id), 'users' => $this->users(),
            'canManage' => $this->canManage(),
        ]);
    }

    /**
     * Server-rendered modal fragment for the asset detail.
     */
    public function modal(int $id): ResponseInterface|string
    {
        $a = $this->db->table('assets')->where('id', $id)->get()->getRowArray();
        if (! $a) {
            return $this->response->setStatusCode(404, 'Not found');
        }

        return view('agent/_asset_modal', [
            'a'         => $a, 'related' => $this->relatedTickets($id), 'users' => $this->users(),
            'canManage' => $this->canManage(),
        ]);
    }

    /**
     * Tickets linked to this asset, filtered to the agent's group scope.
     */
    private function relatedTickets(int $id): array
    {
        $ticketIds = array_column($this->db->table('ticket_assets')->where('asset_id', $id)->get()->getResultArray(), 'ticket_id');

        return $ticketIds ? $this->scopeTickets($this->db->table('tickets')->whereIn('id', $ticketIds)->get()->getResultArray()) : [];
    }

    /**
     * Server-rendered edit-form modal fragment.
     */
    public function editModal(int $id): ResponseInterface|string
    {
        $a = $this->db->table('assets')->where('id', $id)->get()->getRowArray();
        if (! $a) {
            return $this->response->setStatusCode(404, 'Not found');
        }

        // Everyone active, not just requesters — otherwise an agent-held asset
        // has no matching option and silently unassigns on save.
        return view('agent/_asset_edit', [
            'a'      => $a,
            'people' => $this->db->table('users')->select(implode(', ', UserDirectory::COLUMNS))->where('active', 1)->orderBy('name')->get()->getResultArray(),
        ]);
    }

    public function update(int $id): RedirectResponse
    {
        $a = $this->db->table('assets')->where('id', $id)->get()->getRowArray();
        $p = $this->request->getPost();
        if (! $a || empty($p['name'])) {
            $this->toast(lang('Assets.toast.notFoundOrName'), 'warn');

            return redirect()->to('/app/assets');
        }
        $warranty = $a['warranty_until'];
        if (! empty($p['warranty_until'])) {
            $ts = strtotime($p['warranty_until']);
            if ($ts) {
                $warranty = date('Y-m-d H:i:s', $ts);
            }
        }
        $assets = new AssetModel();
        $ok     = $assets->update($id, [
            'name'           => AssetModel::fit('name', (string) $p['name']), 'type' => (string) ($p['type'] ?? $a['type']),
            'model'          => AssetModel::fit('model', (string) ($p['model'] ?? '')) ?: '—', 'serial' => AssetModel::fit('serial', (string) ($p['serial'] ?? '')) ?: '—',
            'user_id'        => ! empty($p['user_id']) ? (int) $p['user_id'] : null,
            'site'           => AssetModel::fit('site', (string) ($p['site'] ?? $a['site'])),
            'status'         => in_array($p['status'] ?? '', array_keys(TH_ASSET_STATUS), true) ? $p['status'] : $a['status'],
            'os'             => AssetModel::fit('os', (string) ($p['os'] ?? '')) ?: '—',
            'warranty_until' => $warranty,
        ]);
        if (! $ok) {
            $this->toast($assets->firstError(), 'warn');

            return redirect()->back();
        }
        $this->toast(lang('Assets.toast.updated', [$a['tag']]));

        // Edit is reachable from the list, a ticket sidebar and the asset page,
        // so return to whichever it was — same reasoning as assign().
        return redirect()->back();
    }

    public function delete(int $id): RedirectResponse
    {
        if (! $this->canManage()) {
            $this->toast(lang('Assets.toast.deleteForbidden'), 'warn');

            return redirect()->back();
        }
        $a = $this->db->table('assets')->where('id', $id)->get()->getRowArray();
        if ($a) {
            $this->db->table('ticket_assets')->where('asset_id', $id)->delete();
            $this->db->table('assets')->where('id', $id)->delete();
            Audit::log('asset.deleted', $a['tag'] . ' — ' . $a['name']);
            $this->toast(lang('Assets.toast.deleted', [$a['tag']]), 'bad');
        }

        return redirect()->to('/app/assets');
    }

    /**
     * People this asset can be handed to. Everyone active is eligible — agents
     * hold laptops too — ranked so the likely candidates surface first.
     */
    public function assignSearch(int $id): ResponseInterface|string
    {
        $a = $this->db->table('assets')->where('id', $id)->get()->getRowArray();
        if (! $a) {
            return $this->response->setStatusCode(404, 'Not found');
        }

        $q      = mb_strtolower(trim((string) $this->request->getGet('q')));
        $people = $this->db->table('users')->select(implode(', ', UserDirectory::COLUMNS))->where('active', 1)->orderBy('name')->get()->getResultArray();

        // How much kit each person already holds, for context in the list.
        $held = [];

        foreach ($this->db->query('SELECT user_id, COUNT(*) n FROM assets WHERE user_id IS NOT NULL GROUP BY user_id')->getResultArray() as $r) {
            $held[(int) $r['user_id']] = (int) $r['n'];
        }

        $scored = [];

        foreach ($people as $u) {
            if ($q !== '') {
                $hay = mb_strtolower($u['name'] . ' ' . $u['email'] . ' ' . ($u['dept'] ?? '') . ' ' . ($u['site'] ?? '') . ' ' . ($u['title'] ?? ''));
                if (! str_contains($hay, $q)) {
                    continue;
                }
            }

            $score = 0;
            $why   = [];
            if ((int) ($a['user_id'] ?? 0) === (int) $u['id']) {
                $score += 100;
                $why[] = lang('Assets.why.current');
            }
            if (! empty($a['site']) && $a['site'] !== '—' && $a['site'] === ($u['site'] ?? '')) {
                $score += 30;
                $why[] = lang('Assets.why.sameSite');
            }
            if (($held[(int) $u['id']] ?? 0) === 0) {
                $score += 5;
                $why[] = lang('Assets.why.none');
            }

            $scored[] = ['u' => $u, 'score' => $score, 'why' => $why, 'held' => $held[(int) $u['id']] ?? 0];
        }

        usort($scored, static fn ($x, $y) => $y['score'] <=> $x['score'] ?: strcmp($x['u']['name'], $y['u']['name']));

        return view('agent/_asset_assign_modal', [
            'a'        => $a, 'q' => (string) $this->request->getGet('q'),
            'results'  => array_slice($scored, 0, 25),
            'listOnly' => $this->request->getGet('list') === '1',
        ]);
    }

    public function assign(int $id): RedirectResponse
    {
        $a = $this->db->table('assets')->where('id', $id)->get()->getRowArray();
        if (! $a) {
            return redirect()->to('/app/assets');
        }
        $userId = $this->request->getPost('user_id');
        $userId = ($userId === '' || $userId === null) ? null : (int) $userId;

        $user = null;
        if ($userId !== null) {
            $user = $this->db->table('users')->select(implode(', ', UserDirectory::COLUMNS))->where('id', $userId)->where('active', 1)->get()->getRowArray();
            if (! $user) {
                $this->toast(lang('Assets.toast.unavailable'), 'warn');

                return redirect()->back();
            }
        }

        $upd = ['user_id' => $userId];
        // Keep status honest without overriding a deliberate choice like "Needs repair".
        if ($userId !== null && $a['status'] === 'In stock') {
            $upd['status'] = 'In use';
        } elseif ($userId === null && $a['status'] === 'In use') {
            $upd['status'] = 'In stock';
        }
        (new AssetModel())->update($id, $upd); // the holder was checked above

        helper('i18n');
        $this->toast($userId === null
            ? lang('Assets.toast.returned', [$a['tag']])
            : (isset($upd['status'])
                ? lang('Assets.toast.assignedStatus', ['tag' => $a['tag'], 'name' => $user['name'], 'status' => th_t('Common.assetStatus.' . $upd['status'], $upd['status'])])
                : lang('Assets.toast.assigned', ['tag' => $a['tag'], 'name' => $user['name']])));

        return redirect()->back();
    }

    /**
     * Raise a ticket pre-linked to this asset.
     */
    public function raiseTicket(int $id): RedirectResponse
    {
        $a = $this->db->table('assets')->where('id', $id)->get()->getRowArray();
        if (! $a) {
            return redirect()->to('/app/assets');
        }
        // Filed under Hardware while that is an active category; otherwise
        // (renamed, switched off) the default one, as a catalog request is.
        $category = in_array('Hardware', TicketValues::allowed('category'), true) ? 'Hardware' : TicketValues::defaultCategory();
        $t        = $this->createTicket([
            'subject' => 'Issue with ' . $a['name'],
            'body'    => 'Raised from asset record ' . $a['tag'] . ' (' . $a['model'] . ', serial ' . $a['serial'] . ').',
            // The holder is the requester; for unassigned kit the agent raising it is.
            'requester_id' => $a['user_id'] ?: (int) $this->me['id'],
            'type'         => 'Incident', 'category' => $category, 'priority' => 'Medium', 'source' => 'Walk-up',
            // group_id omitted on purpose so the routing rules decide.
        ]);
        $this->db->table('ticket_assets')->insert(['ticket_id' => $t['id'], 'asset_id' => $id]);
        $this->toast(lang('Assets.toast.created', [$t['code']]));

        return redirect()->to('/app/tickets/' . $t['code']);
    }

    /**
     * Upsert assets from an open CSV stream (header row first). Returns
     * counts plus a list of per-line problems, or ['error' => message] when
     * the file itself is unusable. Static so it can be exercised without an upload.
     *
     * @param resource $fh
     *
     * @return array{created:int, updated:int, skipped:int, problems:list<string>, error:?string}
     */
    public static function importCsv($fh): array
    {
        $db     = db_connect();
        $assets = new AssetModel();
        $out    = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'problems' => [], 'error' => null];
        $header = fgetcsv($fh);
        if (! is_array($header)) {
            $out['error'] = lang('Assets.csv.empty');

            return $out;
        }
        // Column lookup by name, so column order does not matter; BOM-safe.
        $cols = [];

        foreach ($header as $i => $h) {
            $cols[strtolower(trim(str_replace("\xEF\xBB\xBF", '', (string) $h)))] = $i;
        }
        if (! isset($cols['name'])) {
            $out['error'] = lang('Assets.csv.noHeader');

            return $out;
        }
        $cell = static fn (array $row, string $k): string => isset($cols[$k], $row[$cols[$k]]) ? trim((string) $row[$cols[$k]]) : '';

        $usersByEmail = [];

        foreach ($db->table('users')->select('id, email')->where('active', 1)->get()->getResultArray() as $u) {
            $usersByEmail[strtolower(trim((string) $u['email']))] = (int) $u['id'];
        }
        $types = ['Laptop', 'Mobile', 'Printer', 'Server', 'Switch', 'Dock', 'License'];

        $line = 1;

        while (($row = fgetcsv($fh)) !== false) {
            $line++;
            if ($row === [null] || $row === ['']) {
                continue; // blank line
            }
            if ($line > 5001) {
                $out['problems'][] = lang('Assets.csv.stopped');
                break;
            }
            $name   = AssetModel::fit('name', $cell($row, 'name'));
            $serial = AssetModel::fit('serial', $cell($row, 'serial'));
            $model  = AssetModel::fit('model', $cell($row, 'model'));
            $site   = AssetModel::fit('site', $cell($row, 'site'));
            $type   = $cell($row, 'type');
            $status = $cell($row, 'status');
            $email  = strtolower($cell($row, 'holder_email'));
            if ($name === '') {
                $out['skipped']++;
                $out['problems'][] = lang('Assets.csv.noName', [(string) $line]);

                continue;
            }
            $serialOk = PdqConnect::usableSerial($serial);
            $userId   = null;
            if ($email !== '') {
                $userId = $usersByEmail[$email] ?? null;
                if ($userId === null) {
                    $out['problems'][] = lang('Assets.csv.noUser', ['line' => (string) $line, 'email' => $email]);
                }
            }

            // Match on a real serial first, then on name; nothing is ever deleted.
            $existing = null;
            if ($serialOk) {
                $existing = $db->table('assets')->where('serial', $serial)->get()->getRowArray();
            }
            if (! $existing) {
                $existing = $db->table('assets')->where('name', $name)->get()->getRowArray();
            }

            $fields = ['name' => $name];
            if ($serialOk) {
                $fields['serial'] = $serial;
            }
            if ($model !== '') {
                $fields['model'] = $model;
            }
            if ($site !== '') {
                $fields['site'] = $site;
            }
            $typeMatch = array_values(array_filter($types, static fn ($t) => strcasecmp($t, $type) === 0));
            if ($typeMatch) {
                $fields['type'] = $typeMatch[0];
            }
            $statusMatch = array_values(array_filter(array_keys(TH_ASSET_STATUS), static fn ($s) => strcasecmp($s, $status) === 0));
            if ($statusMatch) {
                $fields['status'] = $statusMatch[0];
            }
            if ($userId !== null) {
                $fields['user_id'] = $userId;
            }

            $saved = $existing
                ? $assets->update((int) $existing['id'], $fields)
                : $assets->insert($fields + [
                    'tag'     => self::freeTag(), 'type' => 'Laptop', 'model' => '—', 'serial' => '—', 'site' => '—', 'os' => '—',
                    'user_id' => null,
                    'status'  => $userId !== null ? 'In use' : 'In stock',
                ]) !== false;
            if (! $saved) {
                $out['skipped']++;
                $out['problems'][] = lang('Assets.csv.refused', ['line' => (string) $line, 'error' => $assets->firstError()]);

                continue;
            }
            $out[$existing ? 'updated' : 'created']++;
        }

        return $out;
    }
}
