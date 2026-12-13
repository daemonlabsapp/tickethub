<?php

use CodeIgniter\Test\CIUnitTestCase;
use Tests\Support\SettingsStub;

/**
 * The outbound URL guard (th_outbound_resolve / th_outbound_url_error /
 * th_outbound_post) that webhooks, webhook automation actions, OIDC
 * discovery and SAML metadata all go through. Only IP literals and names
 * refused before any lookup are used, so nothing here touches DNS or the
 * network.
 *
 * @internal
 */
final class OutboundUrlGuardTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        helper('tickethub');
        SettingsStub::use([]);
    }

    protected function tearDown(): void
    {
        SettingsStub::reset();
        parent::tearDown();
    }

    private function allowPrivate(): void
    {
        SettingsStub::use(['outbound_allow_private' => '1']);
    }

    private function refused(string $url): string
    {
        $error  = null;
        $target = th_outbound_resolve($url, $error);
        $this->assertNull($target, $url . ' should be refused');
        $this->assertIsString($error);

        return $error;
    }

    public function testOnlyHttpAndHttpsAreAllowed(): void
    {
        $this->refused('file:///etc/passwd');

        foreach (['file://93.184.216.34/etc/passwd', 'gopher://93.184.216.34/', 'ftp://93.184.216.34/x', 'dict://93.184.216.34:11211/'] as $url) {
            $this->assertSame('Only http and https URLs are allowed.', $this->refused($url));
            $this->assertSame('Only http and https URLs are allowed.', th_outbound_url_error($url));
        }
        $this->assertSame('That does not look like a valid URL.', $this->refused('not a url'));
    }

    public function testLocalNamesAreRefusedBeforeAnyLookup(): void
    {
        foreach (['http://localhost/hook', 'http://LOCALHOST:8080/', 'https://api.localhost/x', 'http://metadata.google.internal/computeMetadata/v1/', 'http://metadata/'] as $url) {
            $this->assertSame('That host is not allowed.', $this->refused($url));
        }
    }

    public function testLoopbackLinkLocalAndMetadataAreAlwaysRefused(): void
    {
        $urls = [
            'http://127.0.0.1/', 'http://127.10.20.30:8081/', 'http://0.0.0.0/', 'http://[::1]/', 'http://[::]/',
            'http://169.254.169.254/latest/meta-data/', 'http://[fe80::1]/', 'http://[fd00:ec2::254]/',
            'http://[::ffff:169.254.169.254]/', 'http://[::ffff:127.0.0.1]/',
        ];

        foreach ([false, true] as $allowPrivate) {
            if ($allowPrivate) {
                // The admin switch for private networks never opens these.
                $this->allowPrivate();
            }

            foreach ($urls as $url) {
                $this->assertSame('That address (loopback, link-local or cloud metadata) is not allowed.', $this->refused($url));
            }
        }
    }

    public function testPrivateRangesAreRefusedUntilAnAdministratorAllowsThem(): void
    {
        $urls = ['http://10.0.0.5/hook', 'https://172.16.4.1/', 'http://192.168.1.10:8080/', 'http://100.64.0.1/', 'http://[fd12:3456::1]/'];

        foreach ($urls as $url) {
            $this->assertStringStartsWith('That address is on a private or reserved network.', $this->refused($url));
        }

        $this->allowPrivate();

        foreach ($urls as $url) {
            $this->assertNotNull(th_outbound_resolve($url), $url . ' is allowed once private networks are');
        }
        $this->assertSame(['host' => '192.168.1.10', 'port' => 8080, 'ip' => '192.168.1.10', 'private' => true], th_outbound_resolve('http://192.168.1.10:8080/'));
    }

    public function testPublicAddressIsAcceptedAndPinnedWithItsPort(): void
    {
        $this->assertSame(['host' => '93.184.216.34', 'port' => 443, 'ip' => '93.184.216.34', 'private' => false], th_outbound_resolve('https://93.184.216.34/hook'));
        $this->assertSame(['host' => '93.184.216.34', 'port' => 80, 'ip' => '93.184.216.34', 'private' => false], th_outbound_resolve('http://93.184.216.34/'));
        $this->assertSame(['host' => '93.184.216.34', 'port' => 8443, 'ip' => '93.184.216.34', 'private' => false], th_outbound_resolve('https://93.184.216.34:8443/x'));
        $this->assertNull(th_outbound_url_error('https://93.184.216.34/hook'));
    }

    public function testEmptyUrlMeansUseTheDefault(): void
    {
        // Integration base URLs fall back to a built-in default when blank.
        $this->assertNull(th_outbound_url_error(''));
        $this->assertNull(th_outbound_url_error('   '));
    }

    public function testPostToARefusedAddressFailsWithoutConnecting(): void
    {
        $res = th_outbound_post('http://169.254.169.254/latest/meta-data/iam', '{}', ['Content-Type' => 'application/json'], 1);

        $this->assertNull($res['status']);
        $this->assertSame('', $res['body']);
        $this->assertSame('That address (loopback, link-local or cloud metadata) is not allowed.', $res['error']);
    }

    /**
     * The same loopback, link-local or metadata address can be written many
     * ways in IPv6, and some IPv6 forms carry an IPv4 address inside. All of
     * them stay refused even when private networks are allowed.
     */
    public function testEverySpellingOfBlockedAddressesStaysBlockedWhenPrivateIsAllowed(): void
    {
        $this->allowPrivate();

        $leaks = [];

        foreach ([
            'http://[::ffff:7f00:1]:8081/',             // IPv4-mapped loopback, hex
            'http://[::ffff:a9fe:a9fe]/latest/meta-data/', // IPv4-mapped metadata, hex
            'http://[0:0:0:0:0:ffff:7f00:1]/',          // the same, written out
            'http://[0:0:0:0:0:0:0:1]/',                // ::1 written out
            'http://[::127.0.0.1]/',                    // IPv4-compatible
            'http://[64:ff9b::a9fe:a9fe]/',             // NAT64 to metadata
            'http://[2002:7f00:1::]/',                  // 6to4 of loopback
            'http://[fe90::1]/',                        // fe80::/10 beyond fe80:
            'http://0.1.2.3/',                          // 0.0.0.0/8
        ] as $url) {
            if (th_outbound_resolve($url) !== null) {
                $leaks[] = $url;
            }
        }
        $this->assertSame([], $leaks);
    }

    public function testEmbeddedPublicAddressesAreStillAccepted(): void
    {
        $this->assertNotNull(th_outbound_resolve('http://[::ffff:93.184.216.34]/'));
        $this->assertNotNull(th_outbound_resolve('http://[2606:4700:4700::1111]/'));
        $this->assertSame('8.8.8.8', th_outbound_canonical_ip('::ffff:808:808'));
        $this->assertSame('8.8.8.8', th_outbound_canonical_ip('2002:808:808::1'));
        $this->assertNull(th_outbound_canonical_ip('not-an-ip'));
    }
}
