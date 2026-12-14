<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\Saml;
use App\Libraries\Settings;
use CodeIgniter\Test\TestResponse;
use Tests\Support\FeatureTestCase;
use Tests\Support\QueuedCurlRequest;
use Tests\Support\TestIdp;

/**
 * Single sign-on callbacks end to end: generic OpenID Connect, Microsoft
 * Entra ID and the SAML ACS guards.
 *
 * The identity provider is simulated: its discovery document and JWKS are
 * put in the (mock) cache, and its token endpoint / Microsoft Graph are
 * played by Tests\Support\QueuedCurlRequest, so no test reaches the network.
 * id_tokens are really RS256-signed (Tests\Support\TestIdp), so the OIDC
 * path runs its full signature verification.
 *
 * A complete signed SAML assertion is not built here (that would mean
 * re-implementing an IdP's XML signing); the ACS guards that run before the
 * toolkit, and the role mapping (tests/unit/OidcTest), are covered instead.
 *
 * Fixtures: Maya id 1 is the only active Administrator (local), Devin id 2
 * Agent, Jordan id 7 and Camille id 8 Requesters.
 *
 * @internal
 */
final class SsoCallbackTest extends FeatureTestCase
{
    private const ISSUER      = 'https://idp.example.test';
    private const CLIENT      = 'tickethub-test';
    private const STATE       = 'state-0123456789abcdef';
    private const NONCE       = 'nonce-0123456789abcdef';
    private const LABEL       = 'Sign in with SSO';
    private const TENANT      = '0b1e2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
    private const ENTRA_APP   = 'entra-app-id';
    private const ADMIN_GROUP = 'aaaaaaaa-0000-4000-8000-000000000001';
    private const AGENT_GROUP = 'aaaaaaaa-0000-4000-8000-000000000002';

    private QueuedCurlRequest $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = QueuedCurlRequest::install();
    }

    protected function tearDown(): void
    {
        QueuedCurlRequest::uninstall();
        service('superglobals')->setPostArray([]);
        parent::tearDown();
    }

    // ================================================== generic OIDC

    private function enableOidc(array $extra = []): void
    {
        // Creating accounts on first sign-in is off by default; these tests turn it on unless they say otherwise.
        foreach ($extra + ['oidc_enabled' => '1', 'oidc_issuer' => self::ISSUER, 'oidc_client_id' => self::CLIENT, 'oidc_autoprovision' => '1'] as $k => $v) {
            Settings::set($k, $v);
        }
        Settings::flush();

        // What discovery() and jwks() would have fetched and cached.
        cache()->save('oidc_disc_' . md5(self::ISSUER), [
            'issuer'                 => self::ISSUER,
            'authorization_endpoint' => self::ISSUER . '/authorize',
            'token_endpoint'         => self::ISSUER . '/token',
            'jwks_uri'               => self::ISSUER . '/jwks',
        ], 3600);
        cache()->save('oidc_jwks_' . md5(self::ISSUER . '/jwks'), TestIdp::jwks(), 3600);
    }

    private function claims(string $email, string $sub, array $over = []): array
    {
        return $over + [
            'iss'   => self::ISSUER, 'aud' => self::CLIENT, 'sub' => $sub, 'nonce' => self::NONCE,
            'email' => $email, 'email_verified' => true, 'name' => 'Casey Example',
            'iat'   => time(), 'exp' => time() + 300,
        ];
    }

    /**
     * The browser returning from the provider with ?code&state, the token endpoint answering with $claims.
     */
    private function oidcReturn(?array $claims, string $state = self::STATE): TestResponse
    {
        if ($claims !== null) {
            $this->http->queue(200, ['token_type' => 'Bearer', 'id_token' => TestIdp::idToken($claims)]);
        }

        return $this->withSession(['oidc_state' => self::STATE, 'oidc_nonce' => self::NONCE, 'oidc_verifier' => 'verifier-xyz'])
            ->get('auth/oidc/callback', ['code' => 'auth-code-1', 'state' => $state]);
    }

    private function assertRefused(TestResponse $result, string $error): void
    {
        $result->assertRedirectTo('/login');
        $result->assertSessionMissing('user_id');
        $result->assertSessionHas('error', $error);
    }

    private function user(string $email): ?array
    {
        return $this->db->table('users')->where('email', $email)->get()->getRowArray();
    }

    private function audits(string $action): int
    {
        return $this->db->table('audit_log')->where('action', $action)->countAllResults();
    }

    public function testStateMismatchIsRefusedBeforeTheProviderIsCalled(): void
    {
        $this->enableOidc();

        $result = $this->oidcReturn(null, 'forged-state');

        $this->assertRefused($result, self::LABEL . ' failed: invalid state. Please try again.');
        $this->assertSame([], $this->http->sent, 'no code exchange for a forged state');
    }

    public function testCallbackWithoutAStartedSignInIsRefused(): void
    {
        $this->enableOidc();

        $result = $this->get('auth/oidc/callback', ['code' => 'auth-code-1', 'state' => self::STATE]);

        $this->assertRefused($result, self::LABEL . ' failed: invalid state. Please try again.');
        $this->assertSame([], $this->http->sent);
    }

    public function testNonceMismatchIsRefused(): void
    {
        $this->enableOidc();

        $result = $this->oidcReturn($this->claims('new.person@example.org', 'sub-1', ['nonce' => 'replayed-nonce']));

        $this->assertRefused($result, self::LABEL . ' failed: identity token nonce mismatch.');
        $this->assertNull($this->user('new.person@example.org'));
    }

    public function testCodeIsExchangedWithThePkceVerifier(): void
    {
        $this->enableOidc();

        $this->oidcReturn($this->claims('new.person@example.org', 'sub-1'));

        $this->assertCount(1, $this->http->sent);
        $call = $this->http->sent[0];
        $this->assertSame('POST', $call['method']);
        $this->assertSame(self::ISSUER . '/token', $call['url']);
        parse_str($call['body'], $form);
        $this->assertSame('authorization_code', $form['grant_type']);
        $this->assertSame('auth-code-1', $form['code']);
        $this->assertSame('verifier-xyz', $form['code_verifier']);
        $this->assertSame(self::CLIENT, $form['client_id']);
    }

    public function testUnverifiedEmailIsNeverProvisioned(): void
    {
        $this->enableOidc();
        $before = $this->db->table('users')->countAllResults();

        $result = $this->oidcReturn($this->claims('new.person@example.org', 'sub-1', ['email_verified' => false]));

        $this->assertRefused($result, self::LABEL . ' failed: your email address is not verified with the provider.');
        $this->assertSame($before, $this->db->table('users')->countAllResults());
    }

    public function testEmailWithoutAVerifiedClaimCreatesNothing(): void
    {
        $this->enableOidc();
        $claims = $this->claims('new.person@example.org', 'sub-1');
        unset($claims['email_verified']);

        $result = $this->oidcReturn($claims);

        $this->assertRefused($result, self::LABEL . ' failed: the provider did not confirm your email address, so no account can be created for it.');
        $this->assertNull($this->user('new.person@example.org'));
        $this->assertSame(1, $this->audits('oidc.provision_unverified'));
    }

    public function testEmailWithoutAVerifiedClaimNeverLinksAnExistingAccount(): void
    {
        $this->enableOidc();
        $claims = $this->claims('jordan.whitfield@tickethub.co', 'sub-jordan');
        unset($claims['email_verified']);

        $result = $this->oidcReturn($claims);

        $this->assertRefused($result, self::LABEL . ' failed: the provider did not confirm your email address, so it cannot be linked to an existing account.');
        $this->assertNull($this->user('jordan.whitfield@tickethub.co')['sso_subject']);
    }

    public function testAutoprovisionSwitchedOffRefusesUnknownPeople(): void
    {
        $this->enableOidc(['oidc_autoprovision' => '0']);

        $result = $this->oidcReturn($this->claims('new.person@example.org', 'sub-1'));

        $this->assertRefused($result, self::LABEL . ' failed: there is no TicketHub account for new.person@example.org. Ask an administrator to create one.');
        $this->assertNull($this->user('new.person@example.org'));
        $this->assertSame(1, $this->audits('oidc.provision_disabled'));
    }

    public function testAutoprovisionCreatesARequesterBoundToTheProviderSubject(): void
    {
        $this->enableOidc();

        $result = $this->oidcReturn($this->claims('New.Person@Example.org', 'sub-new'));

        $user = $this->user('new.person@example.org');
        $this->assertNotNull($user, 'the account is created with the lower-cased email');
        $this->assertSame('Requester', $user['role']);
        $this->assertSame('oidc', $user['auth_provider']);
        $this->assertSame('oidc|' . self::ISSUER . '|sub-new', $user['sso_subject']);
        $this->assertSame('Casey Example', $user['name']);
        $result->assertRedirectTo('/portal');
        $result->assertSessionHas('user_id', (int) $user['id']);
        $this->assertSame(1, $this->audits('oidc.provisioned'));
    }

    public function testLocalAdministratorIsNeverLinkedByEmail(): void
    {
        $this->enableOidc();

        $result = $this->oidcReturn($this->claims('maya.ortiz@tickethub.co', 'sub-attacker'));

        $this->assertRefused($result, 'That email belongs to a local administrator account. Sign in with its email and password instead.');
        $maya = $this->user('maya.ortiz@tickethub.co');
        $this->assertNull($maya['sso_subject']);
        $this->assertSame('Administrator', $maya['role']);
        $this->assertSame(1, $this->audits('oidc.admin_link_refused'));
    }

    public function testFirstSignInBindsTheSubjectAndASecondIdentityCannotTakeOver(): void
    {
        $this->enableOidc();

        $first = $this->oidcReturn($this->claims('jordan.whitfield@tickethub.co', 'sub-jordan'));
        $first->assertSessionHas('user_id', 7);
        $this->assertSame('oidc|' . self::ISSUER . '|sub-jordan', $this->user('jordan.whitfield@tickethub.co')['sso_subject']);

        // Another account at the provider (or another tenant of a shared
        // issuer) that merely carries the same verified email address.
        $second = $this->oidcReturn($this->claims('jordan.whitfield@tickethub.co', 'sub-impostor'));

        $this->assertRefused($second, self::LABEL . ' failed: this account is linked to a different identity. Contact an administrator.');
        $this->assertSame('oidc|' . self::ISSUER . '|sub-jordan', $this->user('jordan.whitfield@tickethub.co')['sso_subject']);
        $this->assertSame(1, $this->audits('oidc.rebind_refused'));

        // The rightful subject still gets in.
        $this->oidcReturn($this->claims('jordan.whitfield@tickethub.co', 'sub-jordan'))->assertSessionHas('user_id', 7);
    }

    public function testAllowedDomainsRestrictWhoMaySignIn(): void
    {
        $this->enableOidc(['oidc_allowed_domains' => 'tickethub.co, @example.org']);

        $result = $this->oidcReturn($this->claims('someone@gmail.com', 'sub-g'));

        $this->assertRefused($result, self::LABEL . ' failed: accounts from gmail.com cannot sign in here.');
        $this->assertNull($this->user('someone@gmail.com'));
    }

    public function testClaimMappingPromotesAnExistingRequester(): void
    {
        $this->enableOidc(['oidc_agent_claim' => 'groups', 'oidc_agent_value' => 'th-agents']);

        $result = $this->oidcReturn($this->claims('camille.roy@tickethub.co', 'sub-camille', ['groups' => ['staff', 'th-agents']]));

        $camille = $this->user('camille.roy@tickethub.co');
        $this->assertSame('Agent', $camille['role']);
        $this->assertSame(1, (int) $camille['group_id'], 'a new agent lands in the default group');
        $result->assertRedirectTo('/app/dashboard');
        $result->assertSessionHas('role', 'Agent');
        $this->assertSame(1, $this->audits('oidc.role_mapped'));
    }

    // ================================================== Microsoft Entra ID

    private function enableEntra(array $extra = []): void
    {
        // $extra first: with +, the left-hand array's keys win.
        foreach ($extra + [
            'azure_enabled'       => '1', 'azure_client_id' => self::ENTRA_APP, 'azure_tenant_id' => self::TENANT,
            'azure_client_secret' => 'entra-secret', 'azure_autoprovision' => '1',
            'sso_admin_group'     => self::ADMIN_GROUP, 'sso_agent_group' => self::AGENT_GROUP,
        ] as $k => $v) {
            Settings::set($k, $v);
        }
        Settings::flush();
    }

    /**
     * Back from Microsoft: the token endpoint returns an id_token with
     * $claims (merged over valid defaults), then Graph /me returns $profile.
     */
    private function entraReturn(string $oid, array $profile, array $claims = []): TestResponse
    {
        $claims += [
            'tid' => self::TENANT, 'aud' => self::ENTRA_APP, 'oid' => $oid, 'nonce' => 'azure-nonce',
            'exp' => time() + 300, 'iat' => time(),
        ];
        $this->http->queue(200, [
            'token_type' => 'Bearer', 'access_token' => 'graph-access-token',
            'id_token'   => TestIdp::unsigned($claims, ['alg' => 'RS256', 'typ' => 'JWT'], 'not-checked-here'),
        ]);
        $this->http->queue(200, $profile);

        return $this->withSession(['azure_state' => 'azure-state', 'azure_nonce' => 'azure-nonce'])
            ->get('auth/azure/callback', ['code' => 'entra-code', 'state' => 'azure-state']);
    }

    private function bindOid(string $email, string $oid, array $extra = []): void
    {
        $this->db->table('users')->where('email', $email)->update(['azure_oid' => $oid, 'auth_provider' => 'azure'] + $extra);
    }

    public function testEntraStateMismatchIsRefused(): void
    {
        $this->enableEntra();

        $result = $this->withSession(['azure_state' => 'azure-state'])
            ->get('auth/azure/callback', ['code' => 'entra-code', 'state' => 'other']);

        $this->assertRefused($result, 'Microsoft sign-in failed: invalid state. Please try again.');
        $this->assertSame([], $this->http->sent);
    }

    public function testEntraTokenFromAnotherTenantIsRefused(): void
    {
        $this->enableEntra();

        $result = $this->entraReturn('oid-x', ['mail' => 'outsider@example.org'], ['tid' => '11111111-2222-4333-8444-555555555555']);

        $this->assertRefused($result, 'Microsoft sign-in failed: that account is not part of this organisation.');
        $this->assertCount(1, $this->http->sent, 'Graph is never asked about a foreign identity');
        $this->assertNull($this->user('outsider@example.org'));
    }

    public function testEntraAgentGroupProvisionsAnAgent(): void
    {
        $this->enableEntra();

        $result = $this->entraReturn('oid-new', ['mail' => 'Riley.Tech@tickethub.co', 'displayName' => 'Riley Tech'], ['groups' => [self::AGENT_GROUP]]);

        $user = $this->user('riley.tech@tickethub.co');
        $this->assertNotNull($user);
        $this->assertSame('Agent', $user['role']);
        $this->assertSame('oid-new', $user['azure_oid']);
        $this->assertSame(1, (int) $user['group_id']);
        $result->assertRedirectTo('/app/dashboard');
        $result->assertSessionHas('user_id', (int) $user['id']);
        $this->assertSame('Bearer graph-access-token', $this->headerValue($this->http->sent[1]['headers'], 'Authorization'));
    }

    public function testEntraWithoutGroupClaimProvisionsARequesterWhenNoMappingApplies(): void
    {
        $this->enableEntra(['sso_admin_group' => '', 'sso_agent_group' => '']);

        $this->entraReturn('oid-new', ['mail' => 'riley@tickethub.co', 'displayName' => 'Riley'], ['groups' => [self::ADMIN_GROUP]]);

        $this->assertSame('Requester', $this->user('riley@tickethub.co')['role']);
    }

    public function testEntraAdminGroupPromotesABoundRequester(): void
    {
        $this->enableEntra();
        $this->bindOid('jordan.whitfield@tickethub.co', 'oid-jordan');

        $result = $this->entraReturn('oid-jordan', ['mail' => 'jordan.whitfield@tickethub.co'], ['groups' => ['x', strtoupper(self::ADMIN_GROUP)]]);

        $this->assertSame('Administrator', $this->user('jordan.whitfield@tickethub.co')['role']);
        $result->assertSessionHas('role', 'Administrator');
        $this->assertSame(1, $this->audits('sso.role_mapped'));
    }

    public function testEntraMappingDemotesAnAdministratorWhoLeftTheAdminGroup(): void
    {
        $this->enableEntra();
        $this->bindOid('devin.park@tickethub.co', 'oid-devin', ['role' => 'Administrator']);

        $this->entraReturn('oid-devin', ['mail' => 'devin.park@tickethub.co'], ['groups' => [self::AGENT_GROUP]]);

        $this->assertSame('Agent', $this->user('devin.park@tickethub.co')['role']);
    }

    public function testEntraMappingNeverDemotesTheLastActiveAdministrator(): void
    {
        $this->enableEntra();
        $this->bindOid('maya.ortiz@tickethub.co', 'oid-maya');

        $result = $this->entraReturn('oid-maya', ['mail' => 'maya.ortiz@tickethub.co'], ['groups' => []]);

        $this->assertSame('Administrator', $this->user('maya.ortiz@tickethub.co')['role']);
        $result->assertSessionHas('role', 'Administrator');
    }

    public function testEntraMappingKeepsAManualSupervisorPromotion(): void
    {
        $this->enableEntra();
        $this->bindOid('devin.park@tickethub.co', 'oid-devin', ['role' => 'Supervisor']);

        $this->entraReturn('oid-devin', ['mail' => 'devin.park@tickethub.co'], ['groups' => [self::AGENT_GROUP]]);

        $this->assertSame('Supervisor', $this->user('devin.park@tickethub.co')['role']);
    }

    public function testEntraGroupOverageLeavesTheRoleUnchanged(): void
    {
        $this->enableEntra();
        $this->bindOid('devin.park@tickethub.co', 'oid-devin');

        // Too many groups: Entra sends hasgroups instead of the list.
        $this->entraReturn('oid-devin', ['mail' => 'devin.park@tickethub.co'], ['hasgroups' => true])
            ->assertSessionHas('user_id', 2);

        $this->assertSame('Agent', $this->user('devin.park@tickethub.co')['role']);
    }

    public function testEntraNeverLinksALocalAdministratorByEmail(): void
    {
        $this->enableEntra();

        $result = $this->entraReturn('oid-attacker', ['mail' => 'maya.ortiz@tickethub.co'], ['groups' => [self::ADMIN_GROUP]]);

        $this->assertRefused($result, 'That email belongs to a local administrator account. Sign in with its email and password instead.');
        $this->assertNull($this->user('maya.ortiz@tickethub.co')['azure_oid']);
        $this->assertSame(1, $this->audits('sso.admin_link_refused'));
    }

    public function testEntraSecondDirectoryObjectCannotTakeOverABoundAccount(): void
    {
        $this->enableEntra();
        $this->bindOid('jordan.whitfield@tickethub.co', 'oid-jordan');

        $result = $this->entraReturn('oid-impostor', ['mail' => 'jordan.whitfield@tickethub.co']);

        $this->assertRefused($result, 'Microsoft sign-in failed: this account is linked to a different Microsoft identity. Contact an administrator.');
        $this->assertSame('oid-jordan', $this->user('jordan.whitfield@tickethub.co')['azure_oid']);
        $this->assertSame(1, $this->audits('sso.rebind_refused'));
    }

    public function testEntraFirstSignInBindsAnUnboundAccount(): void
    {
        $this->enableEntra();

        $this->entraReturn('oid-jordan', ['mail' => 'jordan.whitfield@tickethub.co'])->assertSessionHas('user_id', 7);

        $this->assertSame('oid-jordan', $this->user('jordan.whitfield@tickethub.co')['azure_oid']);
    }

    public function testEntraAutoprovisionOffRefusesUnknownPeople(): void
    {
        $this->enableEntra(['azure_autoprovision' => '0']);

        $result = $this->entraReturn('oid-new', ['mail' => 'riley@tickethub.co'], ['groups' => [self::AGENT_GROUP]]);

        $this->assertRefused($result, 'Microsoft sign-in failed: no matching account. Ask an administrator to invite you.');
        $this->assertNull($this->user('riley@tickethub.co'));
    }

    public function testEntraBindingIsAudited(): void
    {
        $this->enableEntra();

        $this->entraReturn('oid-jordan', ['mail' => 'jordan.whitfield@tickethub.co'])->assertSessionHas('user_id', 7);

        $this->assertSame(1, $this->audits('sso.linked'), 'binding an account to a directory object is recorded, as for OIDC and SAML');
    }

    public function testEntraLongDisplayNameIsCutToFit(): void
    {
        $this->enableEntra();

        $this->entraReturn('oid-new', ['mail' => 'riley@tickethub.co', 'displayName' => str_repeat('Riley ', 30)]);

        $user = $this->user('riley@tickethub.co');
        $this->assertNotNull($user);
        $this->assertSame(100, mb_strlen($user['name']));
        $this->assertSame('azure', $user['auth_provider']);
    }

    public function testEntraAddressThatIsNotAnEmailCreatesNothing(): void
    {
        $this->enableEntra();
        $before = $this->db->table('users')->countAllResults();

        $result = $this->entraReturn('oid-new', ['userPrincipalName' => 'not-an-address']);

        $this->assertRefused($result, 'Microsoft sign-in failed: your account has no email address we can match.');
        $this->assertSame($before, $this->db->table('users')->countAllResults());
    }

    // ================================================== rules shared by every provider

    public function testOidcBoundAccountIsFoundByItsSubjectAfterTheEmailChanges(): void
    {
        $this->enableOidc();
        $this->db->table('users')->where('id', 7)->update(['sso_subject' => 'oidc|' . self::ISSUER . '|sub-jordan', 'auth_provider' => 'oidc']);
        $before = $this->db->table('users')->countAllResults();

        // Renamed at the provider: the stable subject still names Jordan.
        $result = $this->oidcReturn($this->claims('jordan.w@tickethub.co', 'sub-jordan'));

        $result->assertSessionHas('user_id', 7);
        $this->assertSame($before, $this->db->table('users')->countAllResults(), 'no second account for the same identity');
    }

    public function testOidcSubjectIsMatchedExactly(): void
    {
        $this->enableOidc();
        $this->db->table('users')->where('id', 7)->update(['sso_subject' => 'oidc|' . self::ISSUER . '|sub-jordan', 'auth_provider' => 'oidc']);

        // The column's collation would call these equal; the subject is case-sensitive.
        $result = $this->oidcReturn($this->claims('someone.else@tickethub.co', 'SUB-JORDAN'));

        $other = $this->user('someone.else@tickethub.co');
        $this->assertNotNull($other, 'a new account, not Jordan');
        $this->assertSame('oidc|' . self::ISSUER . '|SUB-JORDAN', $other['sso_subject']);
        $result->assertSessionHas('user_id', (int) $other['id']);
    }

    public function testAdministratorLinkedToAnotherProviderIsNotLinkedByEmail(): void
    {
        $this->enableOidc();
        $this->bindOid('maya.ortiz@tickethub.co', 'oid-maya');

        $result = $this->oidcReturn($this->claims('maya.ortiz@tickethub.co', 'sub-maya'));

        $this->assertRefused($result, 'That email belongs to a local administrator account. Sign in with its email and password instead.');
        $this->assertNull($this->user('maya.ortiz@tickethub.co')['sso_subject']);
        $this->assertSame(1, $this->audits('oidc.admin_link_refused'));
    }

    public function testOidcUnreachableProviderShowsAFixedMessage(): void
    {
        $this->enableOidc();
        $this->http->queueFailure('Could not resolve host: idp.internal.example');

        $result = $this->withSession(['oidc_state' => self::STATE, 'oidc_nonce' => self::NONCE, 'oidc_verifier' => 'verifier-xyz'])
            ->get('auth/oidc/callback', ['code' => 'auth-code-1', 'state' => self::STATE]);

        // The curl error (internal host names) stays in the log.
        $this->assertRefused($result, self::LABEL . ' failed: could not reach the identity provider.');
    }

    /**
     * @param list<string> $lines "Name: value" header lines as cURL receives them
     */
    private function headerValue(array $lines, string $name): ?string
    {
        foreach ($lines as $line) {
            [$k, $v] = array_map('trim', explode(':', (string) $line, 2)) + [1 => ''];
            if (strcasecmp($k, $name) === 0) {
                return $v;
            }
        }

        return null;
    }

    // ================================================== SAML ACS guards

    private function enableSaml(array $extra = []): void
    {
        if (! Saml::available()) {
            $this->fail('onelogin/php-saml is a runtime dependency (composer.json "require") and must be installed');
        }

        foreach ($extra + [
            'saml_enabled'     => '1', 'saml_idp_entity_id' => 'https://idp.example.test/saml',
            'saml_idp_sso_url' => 'https://idp.example.test/saml/sso',
            // Never used to verify anything in these tests: every case is
            // refused before (or by) signature validation.
            'saml_idp_x509cert' => 'MIIBkTCB+wIJAKHBfpegPjMCMA0GCSqGSIb3DQEBCwUAMBExDzANBgNVBAMMBnRlc3RjYTAeFw0yNjAxMDEwMDAwMDBaFw0zNjAxMDEwMDAwMDBaMBExDzANBgNVBAMMBnRlc3RjYQ==',
        ] as $k => $v) {
            Settings::set($k, $v);
        }
        Settings::flush();
    }

    public function testSamlAcsWithoutAResponseIsRefused(): void
    {
        $this->enableSaml();

        $result = $this->post('auth/saml/acs', []);

        $this->assertRefused($result, self::LABEL . ' failed: no SAML response was posted — start from the sign-in page.');
    }

    public function testSamlUnsolicitedResponseIsRefusedByDefault(): void
    {
        $this->enableSaml();
        $response = base64_encode('<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" ID="_x" Version="2.0"/>');

        // No RelayState, and one we never issued: both are IdP-initiated.
        foreach (['', str_repeat('ab', 16)] as $relay) {
            $result = $this->post('auth/saml/acs', ['SAMLResponse' => $response, 'RelayState' => $relay]);

            $this->assertRefused($result, self::LABEL . ' failed: sign-in must start from this site. Use the SSO button on the sign-in page.');
        }
    }

    public function testSamlUnsignedResponseIsRefusedEvenWhenIdpInitiatedIsAllowed(): void
    {
        $this->enableSaml(['saml_allow_idp_initiated' => '1']);
        $before   = $this->db->table('users')->countAllResults();
        $response = base64_encode(
            '<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion"'
            . ' ID="_r1" Version="2.0" IssueInstant="' . gmdate('Y-m-d\TH:i:s\Z') . '">'
            . '<saml:Issuer>https://idp.example.test/saml</saml:Issuer>'
            . '<samlp:Status><samlp:StatusCode Value="urn:oasis:names:tc:SAML:2.0:status:Success"/></samlp:Status>'
            . '<saml:Assertion ID="_a1" Version="2.0" IssueInstant="' . gmdate('Y-m-d\TH:i:s\Z') . '">'
            . '<saml:Issuer>https://idp.example.test/saml</saml:Issuer>'
            . '<saml:Subject><saml:NameID>attacker@tickethub.co</saml:NameID></saml:Subject>'
            . '</saml:Assertion></samlp:Response>',
        );

        $result = $this->post('auth/saml/acs', ['SAMLResponse' => $response]);

        $this->assertRefused($result, self::LABEL . " failed: the identity provider's response could not be verified.");
        $this->assertSame($before, $this->db->table('users')->countAllResults());
    }
}
