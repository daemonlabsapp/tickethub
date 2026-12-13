<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Enums\Role;
use App\Libraries\Audit;
use App\Models\OrganizationModel;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * Admin → Organizations: CRUD plus "claim every user whose email matches the domain".
 */
class OrgsController extends AdminBaseController
{
    /**
     * Tab data: the organizations and how many people belong to each.
     */
    public static function tabData(IncomingRequest $request, ?array $me): array
    {
        $db      = db_connect();
        $members = [];

        foreach ($db->query('SELECT org_id, COUNT(*) AS n FROM users WHERE org_id IS NOT NULL GROUP BY org_id')->getResultArray() as $r) {
            $members[(int) $r['org_id']] = (int) $r['n'];
        }

        return [
            'orgs'       => $db->table('organizations')->orderBy('name')->get()->getResultArray(),
            'orgMembers' => $members,
        ];
    }

    /**
     * Validated payload from the form, or null after a toast.
     */
    private function payload(): ?array
    {
        $p      = $this->request->getPost();
        $name   = trim((string) ($p['name'] ?? ''));
        $domain = strtolower(trim((string) ($p['domain'] ?? '')));
        $domain = ltrim($domain, '@');
        if ($name === '') {
            $this->toast(lang('Admin.msg.orgs.nameRequired'), 'warn');

            return null;
        }
        if ($domain !== '' && ! preg_match(OrganizationModel::DOMAIN_PATTERN, $domain)) {
            $this->toast(lang('Admin.msg.orgs.badDomain'), 'warn');

            return null;
        }

        return [
            'name'   => mb_substr($name, 0, 120),
            'domain' => $domain !== '' ? $domain : null,
            'notes'  => trim((string) ($p['notes'] ?? '')) ?: null,
            // Opt-in: members see (and reply to) each other's tickets. Enforced
            // by App\Libraries\TicketAccess on every request.
            'share_tickets' => empty($p['share_tickets']) ? 0 : 1,
        ];
    }

    /**
     * Give the organization every unassigned user whose email domain matches. Returns how many.
     */
    public static function autoAssign(int $orgId, ?string $domain): int
    {
        if (! $domain) {
            return 0;
        }
        $db = db_connect();
        // Requesters only: staff with a company address are not customers of
        // the organization, and joining one would share their tickets.
        $db->table('users')->where('org_id', null)->where('role', Role::Requester->value)
            ->like('email', '@' . th_like($domain), 'before')->update(['org_id' => $orgId]);

        return (int) $db->affectedRows();
    }

    public function create(): RedirectResponse
    {
        if (! $data = $this->payload()) {
            return redirect()->to('/app/admin/orgs');
        }
        if ($this->db->table('organizations')->where('name', $data['name'])->countAllResults()) {
            $this->toast(lang('Admin.msg.orgs.nameTaken'), 'warn');

            return redirect()->to('/app/admin/orgs');
        }
        $model = new OrganizationModel();
        $id    = $model->insert($data);
        if ($id === false) {
            $this->toast($model->firstError(), 'warn');

            return redirect()->to('/app/admin/orgs');
        }
        $id = (int) $id;
        $n  = $this->request->getPost('auto_assign') ? self::autoAssign($id, $data['domain']) : 0;
        Audit::log('admin.org_added', $data['name'] . ($n ? ' (+' . $n . ' members by domain)' : '')
            . ($data['share_tickets'] ? ' — members can see each other\'s tickets' : ''));
        $this->toast($n ? lang('Admin.msg.orgs.createdMatched', ['n' => $n, 'domain' => $data['domain']]) : lang('Admin.msg.orgs.created'));

        return redirect()->to('/app/admin/orgs');
    }

    public function update(int $id): RedirectResponse
    {
        $org = $this->db->table('organizations')->where('id', $id)->get()->getRowArray();
        if (! $org) {
            $this->toast(lang('Admin.msg.orgs.notFound'), 'warn');

            return redirect()->to('/app/admin/orgs');
        }
        if (! $data = $this->payload()) {
            return redirect()->to('/app/admin/orgs');
        }
        if ($this->db->table('organizations')->where('name', $data['name'])->where('id !=', $id)->countAllResults()) {
            $this->toast(lang('Admin.msg.orgs.nameTakenOther'), 'warn');

            return redirect()->to('/app/admin/orgs');
        }
        $model = new OrganizationModel();
        if (! $model->update($id, $data)) {
            $this->toast($model->firstError(), 'warn');

            return redirect()->to('/app/admin/orgs');
        }
        $n = $this->request->getPost('auto_assign') ? self::autoAssign($id, $data['domain']) : 0;
        Audit::log('admin.org_updated', $data['name'] . ($n ? ' (+' . $n . ' members by domain)' : ''));
        if ((int) ($org['share_tickets'] ?? 0) !== $data['share_tickets']) {
            Audit::log('admin.org_sharing', $data['name'] . ': members can see each other\'s tickets — ' . ($data['share_tickets'] ? 'on' : 'off'));
        }
        $this->toast($n
            ? lang('Admin.msg.orgs.updatedMatched', ['name' => $data['name'], 'n' => $n, 'domain' => $data['domain']])
            : lang('Admin.msg.orgs.updated', [$data['name']]));

        return redirect()->to('/app/admin/orgs');
    }

    public function delete(int $id): RedirectResponse
    {
        $org = $this->db->table('organizations')->where('id', $id)->get()->getRowArray();
        if ($org) {
            // Members are detached, never deleted.
            $this->db->table('users')->where('org_id', $id)->update(['org_id' => null]);
            $this->db->table('organizations')->where('id', $id)->delete();
            Audit::log('admin.org_deleted', $org['name']);
            $this->toast(lang('Admin.msg.orgs.deleted', [$org['name']]), 'bad');
        }

        return redirect()->to('/app/admin/orgs');
    }
}
