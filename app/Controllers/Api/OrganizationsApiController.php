<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Controllers\Admin\OrgsController;
use App\Libraries\Audit;
use App\Models\OrganizationModel;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Organizations: agents read, Administrators write (same rules as Admin → Organizations).
 */
class OrganizationsApiController extends ApiController
{
    public function index(): ResponseInterface
    {
        if (! $this->isAgent()) {
            return $this->fail('Only agents can list organizations', 403);
        }
        $b = $this->db->table('organizations');
        $q = trim((string) $this->request->getGet('q'));
        if ($q !== '') {
            $b->groupStart()->like('name', th_like($q))->orLike('domain', th_like($q))->groupEnd();
        }

        return $this->paginate($b, [$this, 'shape'], 'name', 'ASC');
    }

    public function show(int $id): ResponseInterface
    {
        $o = $this->db->table('organizations')->where('id', $id)->get()->getRowArray();
        if (! $o || (! $this->isAgent() && (int) ($this->me['org_id'] ?? 0) !== $id)) {
            return $this->fail('Organization not found', 404);
        }

        return $this->ok($this->shape($o));
    }

    public function create(): ResponseInterface
    {
        if (! $this->isAdmin()) {
            return $this->fail('Only an Administrator token can create organizations', 403);
        }
        $in = $this->json();
        if ($in === null) {
            return $this->fail('Invalid JSON body', 400);
        }
        $data = $this->validated($in, null);
        if (is_object($data)) {
            return $data;
        }
        $model = new OrganizationModel();
        $id    = $model->insert($data);
        if ($id === false) {
            return $this->fail($model->firstError(), 422);
        }
        $id = (int) $id;
        $n  = ! empty($in['auto_assign']) ? OrgsController::autoAssign($id, $data['domain']) : 0;
        Audit::log('api.org_created', $data['name'] . ($n ? ' (+' . $n . ' members)' : ''));

        return $this->ok($this->shape($this->db->table('organizations')->where('id', $id)->get()->getRowArray()) + ['auto_assigned' => $n], 201);
    }

    public function update(int $id): ResponseInterface
    {
        if (! $this->isAdmin()) {
            return $this->fail('Only an Administrator token can update organizations', 403);
        }
        $o = $this->db->table('organizations')->where('id', $id)->get()->getRowArray();
        if (! $o) {
            return $this->fail('Organization not found', 404);
        }
        $in = $this->json();
        if ($in === null) {
            return $this->fail('Invalid JSON body', 400);
        }
        $data = $this->validated($in + ['name' => $o['name'], 'domain' => $o['domain'], 'notes' => $o['notes']], $id);
        if (is_object($data)) {
            return $data;
        }
        $model = new OrganizationModel();
        if (! $model->update($id, $data)) {
            return $this->fail($model->firstError(), 422);
        }
        $n = ! empty($in['auto_assign']) ? OrgsController::autoAssign($id, $data['domain']) : 0;
        Audit::log('api.org_updated', $data['name'] . ($n ? ' (+' . $n . ' members)' : ''));

        return $this->ok($this->shape($this->db->table('organizations')->where('id', $id)->get()->getRowArray()) + ['auto_assigned' => $n]);
    }

    /**
     * Validated row, or an error response.
     */
    private function validated(array $in, ?int $selfId): array|ResponseInterface
    {
        $name   = trim((string) ($in['name'] ?? ''));
        $domain = ltrim(strtolower(trim((string) ($in['domain'] ?? ''))), '@');
        if ($name === '') {
            return $this->fail('name is required', 422);
        }
        if ($domain !== '' && ! preg_match(OrganizationModel::DOMAIN_PATTERN, $domain)) {
            return $this->fail('domain should look like example.com', 422);
        }
        $dup = $this->db->table('organizations')->where('name', $name);
        if ($selfId) {
            $dup->where('id !=', $selfId);
        }
        if ($dup->countAllResults()) {
            return $this->fail('An organization with that name already exists', 422);
        }

        return [
            'name'  => mb_substr($name, 0, 120), 'domain' => $domain !== '' ? $domain : null,
            'notes' => isset($in['notes']) ? (trim((string) $in['notes']) ?: null) : null,
        ];
    }

    protected function shape(array $o): array
    {
        return [
            'id' => (int) $o['id'], 'name' => $o['name'], 'domain' => $o['domain'],
            // Notes are the service desk's own ("VIP, handle with care"):
            // staff only, never to a requester's token.
            'notes'      => $this->isAgent() ? $o['notes'] : null,
            'members'    => (int) $this->db->table('users')->where('org_id', (int) $o['id'])->countAllResults(),
            'created_at' => $o['created_at'], 'updated_at' => $o['updated_at'],
        ];
    }
}
