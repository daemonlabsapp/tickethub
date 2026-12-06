<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Libraries\Audit;
use App\Libraries\Settings;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * Admin → Single sign-on: Microsoft Entra ID (Azure AD). Generic OIDC, LDAP
 * and SAML live on the Identity tab (IdentityController).
 */
class SsoController extends AdminBaseController
{
    public function save(): RedirectResponse
    {
        $p      = $this->request->getPost();
        $tenant = strtolower(trim((string) ($p['azure_tenant_id'] ?? '')));
        // GUID only: "common"/"organizations" would let any Entra tenant assert
        // one of our users' email addresses (see AuthController::azureTenant).
        if ($tenant !== '' && ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $tenant)) {
            $this->toast(lang('Admin.msg.sso.badTenant'), 'warn');

            return redirect()->to('/app/admin/sso');
        }
        $groupIdRule = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
        $groups      = [];

        foreach (['sso_agent_group', 'sso_admin_group'] as $k) {
            $v = strtolower(trim((string) ($p[$k] ?? '')));
            if ($v !== '' && ! preg_match($groupIdRule, $v)) {
                $this->toast(lang('Admin.msg.sso.badGroupId'), 'warn');

                return redirect()->to('/app/admin/sso');
            }
            $groups[$k] = $v;
        }
        Settings::saveMany([
            'azure_enabled'       => isset($p['azure_enabled']) ? '1' : '0',
            'azure_tenant_id'     => $tenant,
            'azure_client_id'     => trim((string) ($p['azure_client_id'] ?? '')),
            'azure_client_secret' => $p['azure_client_secret'] ?? '',
            'azure_autoprovision' => isset($p['azure_autoprovision']) ? '1' : '0',
        ] + $groups, ['azure_client_secret']);
        Audit::log('admin.sso_saved', 'enabled=' . (isset($p['azure_enabled']) ? '1' : '0'));
        $this->toast(lang('Admin.msg.sso.saved'));

        return redirect()->to('/app/admin/sso');
    }
}
