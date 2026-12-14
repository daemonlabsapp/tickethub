<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Enums\Role;
use App\Libraries\Audit;
use App\Libraries\PdqConnect;
use App\Libraries\Settings;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * Admin → Integrations: PDQ Connect (asset sync) and the JSON API's tokens.
 */
class IntegrationsController extends AdminBaseController
{
    /**
     * Days a new API token lasts when none is given, and at most.
     */
    private const TOKEN_DEFAULT_DAYS = 90;

    private const TOKEN_MAX_DAYS = 365;

    /**
     * Tab data: every API token with the person it acts as, and a token just
     * created (shown exactly once, straight after creation).
     */
    public static function tabData(IncomingRequest $request, ?array $me): array
    {
        return [
            'apiTokens' => db_connect()->query(
                'SELECT t.*, u.name AS who FROM api_tokens t JOIN users u ON u.id = t.user_id ORDER BY t.id DESC',
            )->getResultArray(),
            'freshToken' => session()->getFlashdata('new_api_token'),
        ];
    }

    // ---------- PDQ Connect ----------

    public function savePdq(): RedirectResponse
    {
        $p = $this->request->getPost();
        if ($err = th_outbound_url_error((string) ($p['pdq_base_url'] ?? ''))) {
            $this->toast(lang('Admin.msg.integrations.pdqUrlRejected', [$err]), 'warn');

            return redirect()->to('/app/admin/integrations');
        }
        Settings::saveMany([
            'pdq_enabled'   => isset($p['pdq_enabled']) ? '1' : '0',
            'pdq_api_key'   => $p['pdq_api_key'] ?? '',
            'pdq_base_url'  => rtrim(trim((string) ($p['pdq_base_url'] ?? '')), '/') ?: 'https://app.pdq.com/v1/api',
            'pdq_auto_sync' => isset($p['pdq_auto_sync']) ? '1' : '0',
        ], ['pdq_api_key']);
        Audit::log('admin.pdq_saved', 'enabled=' . (isset($p['pdq_enabled']) ? '1' : '0') . ' autosync=' . (isset($p['pdq_auto_sync']) ? '1' : '0'));
        $this->toast(lang('Admin.msg.integrations.pdqSaved'));

        return redirect()->to('/app/admin/integrations');
    }

    public function testPdq(): RedirectResponse
    {
        if (! PdqConnect::configured()) {
            $this->toast(lang('Admin.msg.integrations.pdqNotConfigured'), 'warn');

            return redirect()->to('/app/admin/integrations');
        }
        $res = PdqConnect::testConnection();
        Audit::log('admin.pdq_test', $res['message']);
        $this->toast($res['message'], $res['ok'] ? 'ok' : 'bad');

        return redirect()->to('/app/admin/integrations');
    }

    public function syncPdq(): RedirectResponse
    {
        if (! PdqConnect::configured()) {
            $this->toast(lang('Admin.msg.integrations.pdqNotConfigured'), 'warn');

            return redirect()->back();
        }
        $res = PdqConnect::sync();
        Audit::log('admin.pdq_sync', $res['message']);
        $this->toast($res['message'], $res['ok'] ? 'ok' : 'bad');

        return redirect()->back();
    }

    // ---------- API tokens ----------

    public function createToken(): RedirectResponse
    {
        $name = trim((string) $this->request->getPost('name'));
        if ($name === '') {
            $this->toast(lang('Admin.msg.api.nameRequired'), 'warn');

            return redirect()->to('/app/admin/integrations');
        }

        // A token acts as one specific person: their role and group scope apply
        // to every call, and the audit trail names them.
        $userId = (int) $this->request->getPost('user_id');
        $actsAs = $this->db->table('users')->where('id', $userId)->where('active', 1)
            ->whereIn('role', Role::STAFF)->get()->getRowArray();
        if (! $actsAs) {
            $this->toast(lang('Admin.msg.api.pickUser'), 'warn');

            return redirect()->to('/app/admin/integrations');
        }
        // Every call made with the token is recorded as that person's. One
        // administrator must not be able to act, and leave an audit trail, in
        // another administrator's name.
        if ($actsAs['role'] === Role::Administrator->value && (int) $actsAs['id'] !== (int) $this->me['id']) {
            $this->toast(lang('Admin.msg.api.noOtherAdmin'), 'warn');

            return redirect()->to('/app/admin/integrations');
        }

        // Every token expires: a forgotten one in a script or a leaked log
        // stops working by itself. Blank means the default.
        $days = trim((string) $this->request->getPost('expires_days'));
        $days = $days === '' ? (string) self::TOKEN_DEFAULT_DAYS : $days;
        if (! ctype_digit($days) || (int) $days < 1 || (int) $days > self::TOKEN_MAX_DAYS) {
            $this->toast(lang('Admin.msg.api.badExpiry', [self::TOKEN_MAX_DAYS]), 'warn');

            return redirect()->to('/app/admin/integrations');
        }
        $expiresAt = date('Y-m-d H:i:s', time() + (int) $days * 86400);

        // Shown once. Only the hash is kept, so this is the single opportunity
        // to copy it — same contract as every other API token worth trusting.
        $token = bin2hex(random_bytes(24));
        $this->db->table('api_tokens')->insert([
            'user_id'     => (int) $actsAs['id'],
            'issued_role' => $actsAs['role'],
            'name'        => mb_substr($name, 0, 60),
            'token_hash'  => hash('sha256', $token),
            'expires_at'  => $expiresAt,
            'created_at'  => date('Y-m-d H:i:s'),
        ]);
        Audit::log('admin.api_token_created', $name . ' (acts as ' . $actsAs['email'] . ($expiresAt ? ', expires ' . $expiresAt : '') . ')');
        $this->session->setFlashdata('new_api_token', $token);
        $this->toast(lang('Admin.msg.api.created'));

        return redirect()->to('/app/admin/integrations');
    }

    public function revokeToken(int $id): RedirectResponse
    {
        $row = $this->db->table('api_tokens')->where('id', $id)->get()->getRowArray();
        if ($row) {
            $this->db->table('api_tokens')->where('id', $id)->update(['revoked_at' => date('Y-m-d H:i:s')]);
            Audit::log('admin.api_token_revoked', $row['name']);
            $this->toast(lang('Admin.msg.api.revoked'));
        }

        return redirect()->to('/app/admin/integrations');
    }
}
