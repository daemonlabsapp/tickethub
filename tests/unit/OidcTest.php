<?php

use App\Libraries\Oidc;
use App\Libraries\Saml;
use CodeIgniter\Test\CIUnitTestCase;
use Tests\Support\QueuedCurlRequest;
use Tests\Support\SettingsStub;
use Tests\Support\TestIdp;

/**
 * The pure parts of single sign-on: id_token verification against the JWKS
 * (signature, algorithm, issuer, audience, lifetime, key rotation),
 * discovery-document checks, and claim/attribute → role mapping.
 *
 * The provider is played by Tests\Support\TestIdp (a key generated per run)
 * and Tests\Support\QueuedCurlRequest (the curlrequest service); the
 * discovery issuer is a public IP literal so the outbound guard needs no DNS.
 *
 * @internal
 */
final class OidcTest extends CIUnitTestCase
{
    private const ISSUER = 'https://93.184.216.34/realms/test';
    private const CLIENT = 'tickethub-test';

    private array $doc = [
        'issuer'                 => self::ISSUER,
        'authorization_endpoint' => self::ISSUER . '/authorize',
        'token_endpoint'         => self::ISSUER . '/token',
        'jwks_uri'               => self::ISSUER . '/jwks',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        helper('tickethub');
        SettingsStub::use(['oidc_enabled' => '1', 'oidc_issuer' => self::ISSUER, 'oidc_client_id' => self::CLIENT]);
    }

    protected function tearDown(): void
    {
        QueuedCurlRequest::uninstall();
        SettingsStub::reset();
        parent::tearDown();
    }

    private function cacheJwks(array $keys = ['a']): void
    {
        cache()->save('oidc_jwks_' . md5($this->doc['jwks_uri']), TestIdp::jwks($keys), 3600);
    }

    private function claims(array $over = []): array
    {
        return $over + [
            'iss' => self::ISSUER, 'aud' => self::CLIENT, 'sub' => 'user-123',
            'email' => 'casey@example.org', 'iat' => time(), 'exp' => time() + 300,
        ];
    }

    private function refusal(string $jwt): string
    {
        try {
            Oidc::verifyIdToken($jwt, $this->doc);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
        $this->fail('The identity token was accepted');
    }

    /* ---------------------------------------------- id_token verification */

    public function testValidTokenReturnsItsClaims(): void
    {
        $this->cacheJwks();

        $claims = Oidc::verifyIdToken(TestIdp::idToken($this->claims()), $this->doc);

        $this->assertSame('user-123', $claims['sub']);
        $this->assertSame('casey@example.org', $claims['email']);
    }

    public function testAudienceMayBeAListContainingUs(): void
    {
        $this->cacheJwks();

        $claims = Oidc::verifyIdToken(TestIdp::idToken($this->claims(['aud' => ['other-app', self::CLIENT]])), $this->doc);

        $this->assertSame('user-123', $claims['sub']);
    }

    public function testTokenSignedWithAnUnknownKeyIsRefusedAfterOneRefetch(): void
    {
        $this->cacheJwks(['a']);
        $http = QueuedCurlRequest::install()->queue(200, TestIdp::jwks(['a']));

        $msg = $this->refusal(TestIdp::idToken($this->claims(), ['kid' => null], 'b'));

        $this->assertSame('identity token signature could not be verified.', $msg);
        $this->assertCount(1, $http->sent, 'the cached set is retried once from the provider, no more');
        $this->assertSame($this->doc['jwks_uri'], $http->sent[0]['url']);
    }

    public function testRotatedSigningKeyIsPickedUpFromTheProvider(): void
    {
        $this->cacheJwks(['a']);
        $http = QueuedCurlRequest::install()->queue(200, TestIdp::jwks(['a', 'b']));

        $claims = Oidc::verifyIdToken(TestIdp::idToken($this->claims(), [], 'b'), $this->doc);

        $this->assertSame('user-123', $claims['sub']);
        $this->assertCount(1, $http->sent);
        // ...and the refreshed set replaces the cached one.
        $this->assertCount(2, cache('oidc_jwks_' . md5($this->doc['jwks_uri']))['keys']);
    }

    public function testTamperedPayloadIsRefused(): void
    {
        $this->cacheJwks();
        QueuedCurlRequest::install()->queue(200, TestIdp::jwks());
        [$h, , $s] = explode('.', TestIdp::idToken($this->claims()));
        $forged    = $h . '.' . TestIdp::b64url((string) json_encode($this->claims(['email' => 'ceo@example.org']))) . '.' . $s;

        $this->assertSame('identity token signature could not be verified.', $this->refusal($forged));
    }

    public function testUnsignedAndSymmetricAlgorithmsAreRefused(): void
    {
        $this->cacheJwks();

        $this->assertSame('unsupported identity token algorithm (none).', $this->refusal(TestIdp::unsigned($this->claims(), ['alg' => 'none'])));

        // Classic confusion: HMAC "signed" with the public key as the secret.
        $pem    = Oidc::rsaPem(TestIdp::jwk()['n'], TestIdp::jwk()['e']);
        $header = TestIdp::b64url((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body   = TestIdp::b64url((string) json_encode($this->claims()));
        $hs256  = $header . '.' . $body . '.' . TestIdp::b64url(hash_hmac('sha256', $header . '.' . $body, (string) $pem, true));
        $this->assertSame('unsupported identity token algorithm (HS256).', $this->refusal($hs256));
    }

    public function testMalformedTokenIsRefused(): void
    {
        $this->assertSame('malformed identity token.', $this->refusal('only.two'));
    }

    public function testWrongIssuerOrAudienceIsRefused(): void
    {
        $this->cacheJwks();

        $this->assertSame('identity token issuer/audience mismatch.', $this->refusal(TestIdp::idToken($this->claims(['iss' => 'https://evil.example']))));
        $this->assertSame('identity token issuer/audience mismatch.', $this->refusal(TestIdp::idToken($this->claims(['aud' => 'someone-else']))));
        $this->assertSame('identity token issuer/audience mismatch.', $this->refusal(TestIdp::idToken($this->claims(['aud' => ['someone-else']]))));
    }

    public function testLifetimeIsEnforcedWithAMinuteOfSkew(): void
    {
        $this->cacheJwks();

        $this->assertSame('identity token has expired.', $this->refusal(TestIdp::idToken($this->claims(['exp' => time() - 120]))));
        $this->assertSame('identity token is not yet valid.', $this->refusal(TestIdp::idToken($this->claims(['nbf' => time() + 600]))));
        // Thirty seconds of clock drift is tolerated.
        $this->assertSame('user-123', Oidc::verifyIdToken(TestIdp::idToken($this->claims(['exp' => time() - 30])), $this->doc)['sub']);
    }

    public function testTokenWithoutASubjectIsRefused(): void
    {
        $this->cacheJwks();
        $claims = $this->claims();
        unset($claims['sub']);

        $this->assertSame('identity token carries no subject.', $this->refusal(TestIdp::idToken($claims)));
    }

    /* ---------------------------------------------- discovery */

    public function testDiscoveryRequiresAnHttpsIssuer(): void
    {
        $this->expectExceptionMessage('OIDC issuer must be an https:// URL.');

        Oidc::discovery('http://93.184.216.34/realms/test');
    }

    public function testDiscoveryRefusesADocumentForAnotherIssuer(): void
    {
        QueuedCurlRequest::install()->queue(200, ['issuer' => 'https://evil.example'] + $this->doc);

        $this->expectExceptionMessage('does not match the configured issuer');

        Oidc::discovery(null, true);
    }

    public function testDiscoveryRefusesEndpointsInsideTheNetwork(): void
    {
        // The server POSTs the client secret to token_endpoint itself, so a
        // document pointing it at cloud metadata or the LAN must be refused.
        QueuedCurlRequest::install()->queue(200, ['token_endpoint' => 'https://169.254.169.254/token'] + $this->doc);

        $this->expectExceptionMessage('Discovery document token_endpoint refused');

        Oidc::discovery(null, true);
    }

    public function testDiscoveryRefusesPlainHttpEndpoints(): void
    {
        QueuedCurlRequest::install()->queue(200, ['jwks_uri' => 'http://93.184.216.34/jwks'] + $this->doc);

        $this->expectExceptionMessage('Discovery document jwks_uri must be https.');

        Oidc::discovery(null, true);
    }

    public function testDiscoveryIsFetchedFromTheWellKnownPathAndCached(): void
    {
        $http = QueuedCurlRequest::install()->queue(200, $this->doc);

        $this->assertSame($this->doc['token_endpoint'], Oidc::discovery()['token_endpoint']);
        $this->assertSame($this->doc['token_endpoint'], Oidc::discovery()['token_endpoint']);

        $this->assertCount(1, $http->sent);
        $this->assertSame(self::ISSUER . '/.well-known/openid-configuration', $http->sent[0]['url']);
    }

    /* ---------------------------------------------- role mapping */

    public function testNoRoleMappingConfiguredLeavesTheRoleAlone(): void
    {
        $this->assertNull(Oidc::roleFromClaims(['groups' => ['th-admins']]));
    }

    public function testClaimRoleMapping(): void
    {
        SettingsStub::use([
            'oidc_admin_claim' => 'groups', 'oidc_admin_value' => 'TH-Admins',
            'oidc_agent_claim' => 'roles', 'oidc_agent_value' => 'agent',
        ]);

        $this->assertSame('Administrator', Oidc::roleFromClaims(['groups' => ['staff', 'th-admins'], 'roles' => 'agent']));
        $this->assertSame('Agent', Oidc::roleFromClaims(['groups' => ['staff'], 'roles' => 'reader agent']));
        $this->assertSame('Agent', Oidc::roleFromClaims(['roles' => 'reader, AGENT']));
        $this->assertSame('Requester', Oidc::roleFromClaims(['groups' => ['th-admins-old'], 'roles' => 'agents']));
        $this->assertSame('Requester', Oidc::roleFromClaims([]));
    }

    public function testClaimHasMatchesWholeValuesOnly(): void
    {
        $this->assertTrue(Oidc::claimHas(['admin' => true], 'admin', 'true'));
        $this->assertFalse(Oidc::claimHas(['admin' => false], 'admin', 'true'));
        $this->assertFalse(Oidc::claimHas(['groups' => 'th-admins-readonly'], 'groups', 'th-admins'));
        $this->assertFalse(Oidc::claimHas(['groups' => [['nested' => 'th-admins']]], 'groups', 'th-admins'));
        $this->assertFalse(Oidc::claimHas([], 'groups', 'th-admins'));
    }

    public function testSamlAttributeRoleMapping(): void
    {
        $this->assertNull(Saml::roleFromAttributes(['memberOf' => ['cn=helpdesk-admins']]));

        SettingsStub::use([
            'saml_admin_attr' => 'memberOf', 'saml_admin_value' => 'cn=helpdesk-admins',
            'saml_agent_attr' => 'memberOf', 'saml_agent_value' => 'cn=helpdesk',
        ]);

        $this->assertSame('Administrator', Saml::roleFromAttributes(['memberOf' => ['cn=staff', 'CN=Helpdesk-Admins']]));
        $this->assertSame('Agent', Saml::roleFromAttributes(['memberOf' => ['cn=helpdesk']]));
        $this->assertSame('Requester', Saml::roleFromAttributes(['memberOf' => ['cn=helpdesk-readers']]));
        $this->assertSame('Requester', Saml::roleFromAttributes([]));
    }
}
