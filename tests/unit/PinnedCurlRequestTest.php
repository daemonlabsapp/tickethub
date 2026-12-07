<?php

declare(strict_types=1);

use App\Libraries\Http\PinnedCurlRequest;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Services;
use Tests\Support\SettingsStub;

/**
 * The client OIDC and PDQ Connect use for administrator-configured
 * addresses. Every request is checked, then held to the address that was
 * checked (CURLOPT_RESOLVE), so a DNS answer that changes after the check
 * cannot move the request, or the credentials it carries, into the network;
 * and it never follows a redirect. The cURL options are captured instead of
 * sent, and only IP literals are used, so nothing here touches DNS or the
 * network.
 *
 * @internal
 */
final class PinnedCurlRequestTest extends CIUnitTestCase
{
    /**
     * @var list<array<int, mixed>>
     */
    private static array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        helper('tickethub');
        SettingsStub::use([]);
        self::$sent = [];
    }

    protected function tearDown(): void
    {
        SettingsStub::reset();
        parent::tearDown();
    }

    private function client(array $options = []): PinnedCurlRequest
    {
        $config = config(App::class);

        return new class ($config, new URI(), new Response($config), $options + ['http_errors' => false]) extends PinnedCurlRequest {
            protected function sendRequest(array $curlOptions = []): string
            {
                PinnedCurlRequestTest::record($curlOptions);

                return "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n{}";
            }
        };
    }

    /**
     * @param array<int, mixed> $curlOptions
     */
    public static function record(array $curlOptions): void
    {
        self::$sent[] = $curlOptions;
    }

    public function testARequestIsHeldToTheAddressThatWasChecked(): void
    {
        $this->client()->get('https://93.184.216.34/.well-known/openid-configuration', ['headers' => ['Authorization' => 'Bearer secret']]);

        $this->assertCount(1, self::$sent);
        $this->assertSame(['93.184.216.34:443:93.184.216.34'], self::$sent[0][CURLOPT_RESOLVE]);
        $this->assertFalse(self::$sent[0][CURLOPT_FOLLOWLOCATION]);
        $this->assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS, self::$sent[0][CURLOPT_PROTOCOLS]);
    }

    public function testTheHostNameIsKeptAndOnlyItsAddressIsFixed(): void
    {
        // What the client does once th_outbound_resolve() has approved a name:
        // cURL keeps the host name for TLS (SNI and certificate checks) but
        // connects only to the approved address, never to a fresh lookup.
        $opts = PinnedCurlRequest::pinOptions([CURLOPT_FOLLOWLOCATION => 1, CURLOPT_MAXREDIRS => 5], ['host' => 'idp.example.com', 'port' => 443, 'ip' => '203.0.113.10']);
        $this->assertSame(['idp.example.com:443:203.0.113.10'], $opts[CURLOPT_RESOLVE]);
        $this->assertFalse($opts[CURLOPT_FOLLOWLOCATION]);
        $this->assertArrayNotHasKey(CURLOPT_MAXREDIRS, $opts);

        $v6 = PinnedCurlRequest::pinOptions([], ['host' => 'idp.example.com', 'port' => 8443, 'ip' => '2606:4700::1111']);
        $this->assertSame(['idp.example.com:8443:[2606:4700::1111]'], $v6[CURLOPT_RESOLVE]);
    }

    public function testRedirectsAreNotFollowedEvenWhenAsked(): void
    {
        $this->client(['allow_redirects' => true])->get('https://93.184.216.34/token');

        $this->assertFalse(self::$sent[0][CURLOPT_FOLLOWLOCATION]);
        $this->assertArrayNotHasKey(CURLOPT_MAXREDIRS, self::$sent[0]);
    }

    public function testBlockedAddressesAreRefusedBeforeAnythingIsSent(): void
    {
        foreach (['http://169.254.169.254/latest/meta-data/', 'https://127.0.0.1/userinfo', 'https://10.0.0.5/api', 'https://[::ffff:169.254.169.254]/', 'http://localhost/x'] as $url) {
            try {
                $this->client()->get($url, ['headers' => ['Authorization' => 'Bearer secret']]);
                $this->fail($url . ' should be refused');
            } catch (HTTPException $e) {
                $this->assertStringStartsWith('Outbound request refused:', $e->getMessage());
            }
        }
        $this->assertSame([], self::$sent, 'nothing was sent');
    }

    public function testPrivateNetworksFollowTheAdminSwitch(): void
    {
        SettingsStub::use(['outbound_allow_private' => '1']);
        $this->client()->get('https://10.0.0.5/api/devices');

        $this->assertSame(['10.0.0.5:443:10.0.0.5'], self::$sent[0][CURLOPT_RESOLVE]);
    }

    public function testTheServiceIsThePinnedClient(): void
    {
        $this->assertInstanceOf(PinnedCurlRequest::class, Services::outboundcurl([], false));
    }
}
