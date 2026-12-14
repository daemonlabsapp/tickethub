<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Libraries\Audit;
use App\Libraries\Ldap;
use App\Libraries\Oidc;
use App\Libraries\Saml;
use App\Libraries\SecurityNotice;
use App\Libraries\Settings;
use App\Libraries\Users;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;
use Throwable;

/**
 * Admin → Identity tab: MFA policy, generic OIDC, LDAP/AD, SAML. Routes in Config/Routes/identity.php.
 */
class IdentityController extends AdminBaseController
{
    private const TAB = '/app/admin/identity';

    /**
     * Tab data: who has two-factor sign-in, and the addresses an identity provider needs.
     */
    public static function tabData(IncomingRequest $request, ?array $me): array
    {
        try {
            $mfaUsers = db_connect()->table('users')->select('id, name, email, role, totp_enabled_at, auth_provider')
                ->where('totp_enabled_at IS NOT NULL', null, false)->orderBy('name')->get()->getResultArray();
        } catch (Throwable $e) {
            $mfaUsers = []; // migration not applied yet
        }

        return [
            'mfaUsers'        => $mfaUsers,
            'ldapAvailable'   => Ldap::available(),
            'oidcCallback'    => site_url('auth/oidc/callback'),
            'samlAvailable'   => Saml::available(),
            'samlAcsUrl'      => site_url('auth/saml/acs'),
            'samlMetadataUrl' => site_url('auth/saml/metadata'),
            'samlEntityId'    => Saml::available() ? Saml::spEntityId() : site_url('auth/saml/metadata'),
        ];
    }

    public function saveMfa(): RedirectResponse
    {
        $policy = (string) $this->request->getPost('mfa_required_roles');
        if (! in_array($policy, ['none', 'agents', 'all'], true)) {
            $policy = 'none';
        }
        Settings::set('mfa_required_roles', $policy);
        Audit::log('settings.mfa_policy', $policy);
        $this->toast(lang('Admin.msg.identity.mfaSaved'));

        return redirect()->to(self::TAB);
    }

    /**
     * `sso_required_roles` (none | agents | all): blocks a plain local
     * password for accounts in scope — they must use one of the configured
     * SSO methods, or LDAP where that applies. Administrators are always
     * exempt, whatever the policy says, so a broken IdP can never lock
     * everyone out of their own instance; see AuthController::localLoginBlocked().
     */
    public function saveSsoPolicy(): RedirectResponse
    {
        $policy = (string) $this->request->getPost('sso_required_roles');
        if (! in_array($policy, ['none', 'agents', 'all'], true)) {
            $policy = 'none';
        }
        Settings::set('sso_required_roles', $policy);
        Audit::log('settings.sso_required_policy', $policy);
        $this->toast(lang('Admin.msg.identity.ssoPolicySaved'));

        return redirect()->to(self::TAB);
    }

    public function resetTwoFactor(int $id): RedirectResponse
    {
        $u = $this->db->table('users')->where('id', $id)->get()->getRowArray();
        if (! $u) {
            $this->toast(lang('Admin.msg.identity.userGone'), 'warn');

            return redirect()->to(self::TAB);
        }
        $this->db->table('users')->where('id', $id)->update([
            'totp_secret' => null, 'totp_enabled_at' => null, 'totp_recovery' => null,
        ]);
        // Their sessions and remembered devices were 2FA-backed. A reset usually
        // means a lost or stolen phone, so every one of them signs in fresh.
        Users::signOutEverywhere($id);
        Audit::log('2fa.reset_by_admin', $u['email'] . ' by ' . $this->me['email'], $id);
        SecurityNotice::send((string) $u['email'], (string) ($u['name'] ?? ''), SecurityNotice::MFA_RESET);
        $this->toast(lang('Admin.msg.identity.mfaReset', [$u['name']]));

        return redirect()->to(self::TAB);
    }

    public function saveOidc(): RedirectResponse
    {
        $p      = $this->request->getPost();
        $issuer = rtrim(trim((string) ($p['oidc_issuer'] ?? '')), '/');
        if ($issuer !== '' && ! preg_match('#^https://[^\s/]+#i', $issuer)) {
            $this->toast(lang('Admin.msg.identity.issuerHttps'), 'warn');

            return redirect()->to(self::TAB);
        }
        $scopes = trim((string) ($p['oidc_scopes'] ?? ''));
        Settings::saveMany([
            'oidc_enabled'         => isset($p['oidc_enabled']) ? '1' : '0',
            'oidc_issuer'          => $issuer,
            'oidc_client_id'       => trim((string) ($p['oidc_client_id'] ?? '')),
            'oidc_client_secret'   => $p['oidc_client_secret'] ?? '',
            'oidc_scopes'          => $scopes !== '' ? $scopes : 'openid profile email',
            'oidc_button_label'    => mb_substr(trim((string) ($p['oidc_button_label'] ?? '')), 0, 40),
            'oidc_agent_claim'     => trim((string) ($p['oidc_agent_claim'] ?? '')),
            'oidc_agent_value'     => trim((string) ($p['oidc_agent_value'] ?? '')),
            'oidc_admin_claim'     => trim((string) ($p['oidc_admin_claim'] ?? '')),
            'oidc_admin_value'     => trim((string) ($p['oidc_admin_value'] ?? '')),
            'oidc_allowed_domains' => strtolower(trim((string) ($p['oidc_allowed_domains'] ?? ''))),
            'oidc_autoprovision'   => isset($p['oidc_autoprovision']) ? '1' : '0',
        ], ['oidc_client_secret']);
        if ($issuer !== '') {
            cache()->delete('oidc_disc_' . md5($issuer));
        }
        Audit::log('settings.oidc', $issuer !== '' ? $issuer : '(cleared)');
        $this->toast(lang('Admin.msg.sso.saved'));
        $this->warnOpenSignUp('oidc');

        return redirect()->to(self::TAB);
    }

    /**
     * Fetch the discovery document for the saved issuer and report what it offers.
     */
    public function testOidc(): RedirectResponse
    {
        try {
            $doc  = Oidc::discovery(null, true);
            $bits = [];

            foreach (['authorization_endpoint', 'token_endpoint', 'userinfo_endpoint', 'jwks_uri'] as $k) {
                $bits[] = lang('Admin.msg.identity.discoveryItem', ['key' => $k, 'state' => ! empty($doc[$k]) ? lang('Admin.msg.identity.discoveryYes') : lang('Admin.msg.identity.discoveryMissing')]);
            }
            $algs = implode(', ', (array) ($doc['id_token_signing_alg_values_supported'] ?? []));
            $this->toast($algs
                ? lang('Admin.msg.identity.discoveryOkAlgs', ['list' => implode(' · ', $bits), 'algs' => $algs])
                : lang('Admin.msg.identity.discoveryOk', ['list' => implode(' · ', $bits)]));
        } catch (Throwable $e) {
            $this->toast(lang('Admin.msg.identity.discoveryFailed', [$e->getMessage()]), 'warn');
        }

        return redirect()->to(self::TAB);
    }

    public function saveLdap(): RedirectResponse
    {
        $p   = $this->request->getPost();
        $enc = (string) ($p['ldap_encryption'] ?? 'starttls');
        if (! in_array($enc, ['none', 'starttls', 'ldaps'], true)) {
            $enc = 'starttls';
        }
        $port   = (int) ($p['ldap_port'] ?? 0);
        $filter = trim((string) ($p['ldap_user_filter'] ?? ''));
        if ($filter !== '' && ! str_contains($filter, '{login}')) {
            $this->toast(lang('Admin.msg.identity.ldapFilter'), 'warn');

            return redirect()->to(self::TAB);
        }
        $attr = static fn (string $k) => preg_replace('/[^A-Za-z0-9-]/', '', (string) ($p[$k] ?? '')) ?? '';
        Settings::saveMany([
            'ldap_enabled'        => isset($p['ldap_enabled']) ? '1' : '0',
            'ldap_host'           => trim((string) ($p['ldap_host'] ?? '')),
            'ldap_port'           => $port > 0 && $port < 65536 ? (string) $port : '',
            'ldap_encryption'     => $enc,
            'ldap_bind_dn'        => trim((string) ($p['ldap_bind_dn'] ?? '')),
            'ldap_bind_password'  => $p['ldap_bind_password'] ?? '',
            'ldap_base_dn'        => trim((string) ($p['ldap_base_dn'] ?? '')),
            'ldap_user_filter'    => $filter,
            'ldap_attr_email'     => $attr('ldap_attr_email'),
            'ldap_attr_name'      => $attr('ldap_attr_name'),
            'ldap_attr_title'     => $attr('ldap_attr_title'),
            'ldap_attr_phone'     => $attr('ldap_attr_phone'),
            'ldap_attr_dept'      => $attr('ldap_attr_dept'),
            'ldap_agent_group_dn' => trim((string) ($p['ldap_agent_group_dn'] ?? '')),
            'ldap_admin_group_dn' => trim((string) ($p['ldap_admin_group_dn'] ?? '')),
            'ldap_create_users'   => isset($p['ldap_create_users']) ? '1' : '0',
        ], ['ldap_bind_password']);
        Audit::log('settings.ldap', trim((string) ($p['ldap_host'] ?? '')) ?: '(cleared)');
        if ($enc === 'none' && isset($p['ldap_enabled'])) {
            // Allowed (a lab, or a link already encrypted another way), but said plainly.
            Audit::log('admin.ldap_unencrypted', (string) ($p['ldap_host'] ?? ''));
            $this->toast(lang('Admin.msg.identity.ldapClear'), 'warn');
        } else {
            $this->toast(Ldap::available() ? lang('Admin.msg.identity.ldapSaved') : lang('Admin.msg.identity.ldapSavedNoExt'), Ldap::available() ? 'ok' : 'warn');
        }

        return redirect()->to(self::TAB);
    }

    public function testLdap(): RedirectResponse
    {
        $r = Ldap::test();
        $this->toast($r['ok'] ? lang('Admin.msg.identity.ldapOk', [$r['message']]) : lang('Admin.msg.identity.ldapFailed', [$r['message']]), $r['ok'] ? 'ok' : 'warn');

        return redirect()->to(self::TAB);
    }

    public function saveSaml(): RedirectResponse
    {
        if (! Saml::available()) {
            $this->toast(lang('Admin.msg.identity.samlNoPackage'), 'warn');
        }
        $p = $this->request->getPost();
        Settings::saveMany([
            'saml_enabled'             => isset($p['saml_enabled']) ? '1' : '0',
            'saml_idp_entity_id'       => trim((string) ($p['saml_idp_entity_id'] ?? '')),
            'saml_idp_sso_url'         => trim((string) ($p['saml_idp_sso_url'] ?? '')),
            'saml_idp_x509cert'        => trim((string) ($p['saml_idp_x509cert'] ?? '')),
            'saml_sp_entity_id'        => trim((string) ($p['saml_sp_entity_id'] ?? '')),
            'saml_button_label'        => mb_substr(trim((string) ($p['saml_button_label'] ?? '')), 0, 40),
            'saml_attr_email'          => trim((string) ($p['saml_attr_email'] ?? '')),
            'saml_attr_name'           => trim((string) ($p['saml_attr_name'] ?? '')),
            'saml_agent_attr'          => trim((string) ($p['saml_agent_attr'] ?? '')),
            'saml_agent_value'         => trim((string) ($p['saml_agent_value'] ?? '')),
            'saml_admin_attr'          => trim((string) ($p['saml_admin_attr'] ?? '')),
            'saml_admin_value'         => trim((string) ($p['saml_admin_value'] ?? '')),
            'saml_allowed_domains'     => strtolower(trim((string) ($p['saml_allowed_domains'] ?? ''))),
            'saml_allow_idp_initiated' => isset($p['saml_allow_idp_initiated']) ? '1' : '0',
            'saml_autoprovision'       => isset($p['saml_autoprovision']) ? '1' : '0',
        ]);
        Audit::log('settings.saml', trim((string) ($p['saml_idp_entity_id'] ?? '')) ?: '(cleared)');
        if (Saml::available()) {
            $this->toast(lang('Admin.msg.identity.samlSaved'));
        }
        $this->warnOpenSignUp('saml');

        return redirect()->to(self::TAB);
    }

    /**
     * Creating accounts on first sign-in with no allowed domains lets anyone
     * the identity provider knows in: with a public one (Google, a personal
     * Microsoft account) that is anyone at all. Allowed, but said plainly.
     */
    private function warnOpenSignUp(string $provider): void
    {
        if (Settings::get($provider . '_enabled') === '1' && Settings::get($provider . '_autoprovision') === '1'
            && trim(Settings::get($provider . '_allowed_domains')) === '') {
            Audit::log('settings.' . $provider . '_open_signup');
            $this->toast(lang('Admin.msg.identity.openSignUp'), 'warn');
        }
    }

    /**
     * Import entity ID, SSO URL and signing cert from the IdP's own metadata document.
     */
    public function fetchSamlMetadata(): RedirectResponse
    {
        $url = trim((string) $this->request->getPost('saml_metadata_url'));
        if ($url === '') {
            $this->toast(lang('Admin.msg.identity.metadataUrlFirst'), 'warn');

            return redirect()->to(self::TAB);
        }

        try {
            $idp = Saml::fetchIdpMetadata($url);
            Settings::saveMany([
                'saml_idp_entity_id' => (string) $idp['entityId'],
                'saml_idp_sso_url'   => (string) ($idp['singleSignOnService']['url'] ?? ''),
                'saml_idp_x509cert'  => (string) $idp['x509cert'],
            ]);
            Audit::log('settings.saml_metadata_fetched', $url);
            $this->toast(lang('Admin.msg.identity.metadataImported'));
        } catch (Throwable $e) {
            $this->toast(lang('Admin.msg.identity.metadataFailed', [$e->getMessage()]), 'warn');
        }

        return redirect()->to(self::TAB);
    }
}
