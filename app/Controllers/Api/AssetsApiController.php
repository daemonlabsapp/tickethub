<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Controllers\AssetsController;
use App\Libraries\Audit;
use App\Models\AssetModel;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Assets. Agents see and edit everything; a requester token sees only assets assigned to it.
 * Writes go through App\Models\AssetModel.
 */
class AssetsApiController extends ApiController
{
    public function index(): ResponseInterface
    {
        $b = $this->db->table('assets');
        if (! $this->isAgent()) {
            $b->where('user_id', (int) $this->me['id']);
        }
        $q = trim((string) $this->request->getGet('q'));
        if ($q !== '') {
            $b->groupStart()->like('name', th_like($q))->orLike('tag', th_like($q))->orLike('serial', th_like($q))->orLike('model', th_like($q))->groupEnd();
        }

        foreach (['type', 'status', 'site'] as $f) {
            if (($v = trim((string) $this->request->getGet($f))) !== '') {
                $b->where($f, $v);
            }
        }
        if ($uid = (int) $this->request->getGet('user_id')) {
            $b->where('user_id', $uid);
        }

        return $this->paginate($b, [$this, 'shape'], 'id', 'DESC');
    }

    public function show(int $id): ResponseInterface
    {
        $a = $this->db->table('assets')->where('id', $id)->get()->getRowArray();
        if (! $a || (! $this->isAgent() && (int) $a['user_id'] !== (int) $this->me['id'])) {
            return $this->fail('Asset not found', 404);
        }

        return $this->ok($this->shape($a));
    }

    public function create(): ResponseInterface
    {
        if (! $this->isAgent()) {
            return $this->fail('Only agents can create assets', 403);
        }
        $in = $this->json();
        if ($in === null) {
            return $this->fail('Invalid JSON body', 400);
        }
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            return $this->fail('name is required', 422);
        }
        $row = $this->fields($in, []);
        if (is_object($row)) {
            return $row;
        }

        $tag = AssetsController::freeTag();
        $row += [
            'tag'            => $tag, 'type' => 'Laptop', 'model' => '—', 'serial' => '—', 'site' => '—', 'os' => '—',
            'status'         => ! empty($row['user_id']) ? 'In use' : 'In stock',
            'warranty_until' => date('Y-m-d H:i:s', time() + 365 * 86400),
        ];
        $assets = new AssetModel();
        $id     = $assets->insert($row);
        if ($id === false) {
            return $this->fail($assets->firstError(), 422);
        }
        Audit::log('api.asset_created', $tag . ' ' . $name);

        return $this->ok($this->shape($this->db->table('assets')->where('id', (int) $id)->get()->getRowArray()), 201);
    }

    public function update(int $id): ResponseInterface
    {
        if (! $this->isAgent()) {
            return $this->fail('Only agents can edit assets', 403);
        }
        $a = $this->db->table('assets')->where('id', $id)->get()->getRowArray();
        if (! $a) {
            return $this->fail('Asset not found', 404);
        }
        $in = $this->json();
        if ($in === null) {
            return $this->fail('Invalid JSON body', 400);
        }
        $upd = $this->fields($in, $a);
        if (is_object($upd)) {
            return $upd;
        }
        if (! $upd) {
            return $this->fail('Nothing to change', 422);
        }
        $assets = new AssetModel();
        if (! $assets->update($id, $upd)) {
            return $this->fail($assets->firstError(), 422);
        }
        Audit::log('api.asset_updated', $a['tag']);

        return $this->ok($this->shape($this->db->table('assets')->where('id', $id)->get()->getRowArray()));
    }

    /**
     * Validated writable fields present in $in; error response on a bad value.
     */
    private function fields(array $in, array $current): array|ResponseInterface
    {
        $out = [];

        foreach (['name', 'model', 'serial', 'site', 'os', 'status'] as $k) {
            if (array_key_exists($k, $in)) {
                $v = AssetModel::fit($k, (string) $in[$k]);
                if ($k === 'name' && $v === '') {
                    return $this->fail('name cannot be empty', 422);
                }
                $out[$k] = $v !== '' ? $v : '—';
            }
        }
        if (array_key_exists('status', $in) && ! isset(TH_ASSET_STATUS[$out['status']])) {
            return $this->fail('status must be one of ' . implode(', ', array_keys(TH_ASSET_STATUS)), 422);
        }
        if (array_key_exists('type', $in)) {
            $t = trim((string) $in['type']);
            if (! in_array($t, AssetModel::TYPES, true)) {
                return $this->fail('type must be one of ' . implode(', ', AssetModel::TYPES), 422);
            }
            $out['type'] = $t;
        }
        if (array_key_exists('user_id', $in)) {
            $uid = $in['user_id'] === null || $in['user_id'] === '' ? null : (int) $in['user_id'];
            if ($uid && ! $this->db->table('users')->where('id', $uid)->countAllResults()) {
                return $this->fail('user_id does not match a user', 422);
            }
            $out['user_id'] = $uid;
            if (! array_key_exists('status', $in) && ($current['status'] ?? '') !== 'Retired') {
                $out['status'] = $uid ? 'In use' : 'In stock';
            }
        }
        if (array_key_exists('warranty_until', $in)) {
            $ts = $in['warranty_until'] ? strtotime((string) $in['warranty_until']) : null;
            if ($in['warranty_until'] && ! $ts) {
                return $this->fail('warranty_until is not a date', 422);
            }
            $out['warranty_until'] = $ts ? date('Y-m-d H:i:s', $ts) : null;
        }

        return $out;
    }

    protected function shape(array $a): array
    {
        return [
            'id'             => (int) $a['id'], 'tag' => $a['tag'], 'name' => $a['name'], 'type' => $a['type'],
            'model'          => $a['model'], 'serial' => $a['serial'], 'site' => $a['site'], 'status' => $a['status'], 'os' => $a['os'],
            'assigned_to'    => $this->userRef($a['user_id'] ? (int) $a['user_id'] : null),
            'warranty_until' => $a['warranty_until'],
            'pdq_device_id'  => $a['pdq_device_id'] ?? null,
            'url'            => site_url('app/assets/' . $a['id']),
        ];
    }
}
