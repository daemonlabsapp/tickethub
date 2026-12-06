<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\Csp;
use Config\Services;
use Tests\Support\FeatureTestCase;

/**
 * The Content-Security-Policy on real pages: the header's nonce is the one
 * every inline <script> on the page carries, and the page also
 * gets a Permissions-Policy. (What the policy allows is in tests/unit/CspTest.)
 *
 * @internal
 */
final class CspHeaderTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Csp::reset(); // one PHP process serves many test requests
    }

    protected function tearDown(): void
    {
        Csp::reset();
        parent::tearDown();
    }

    /**
     * @return array{0: string, 1: string} [nonce, body]
     */
    private function fetch(string $path, array $session = []): array
    {
        // A new PHP request starts with a new response object; in this process
        // the shared one would still carry the previous request's policy.
        Services::resetSingle('response');
        $result = $this->withSession($session)->get($path);
        $result->assertOK();
        $csp = $result->response()->getHeaderLine('Content-Security-Policy');
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-([A-Za-z0-9_-]{24})'/", $csp);
        preg_match("/'nonce-([A-Za-z0-9_-]{24})'/", $csp, $m);
        $this->assertStringContainsString('camera=()', $result->response()->getHeaderLine('Permissions-Policy'));

        return [$m[1], $result->response()->getBody()];
    }

    private function assertEveryInlineBlockCarries(string $nonce, string $body): void
    {
        preg_match_all('/<script\b[^>]*>/i', $body, $tags);

        foreach ($tags[0] as $tag) {
            if (! preg_match('/\ssrc=/i', $tag)) {
                $this->assertStringContainsString('nonce="' . $nonce . '"', $tag, 'inline script without the nonce: ' . $tag);
            }
        }
    }

    public function testTheSignInPage(): void
    {
        [$nonce, $body] = $this->fetch('login');
        $this->assertEveryInlineBlockCarries($nonce, $body);
    }

    public function testTheAdminAreaWithItsInlineScripts(): void
    {
        [$nonce, $body] = $this->fetch('app/admin/agents', $this->sessionFor(1));
        $this->assertStringContainsString('<script nonce="' . $nonce . '"', $body, 'the admin page has inline script');
        $this->assertEveryInlineBlockCarries($nonce, $body);
    }

    public function testEveryRequestGetsItsOwnNonce(): void
    {
        // No reset in between: the filter starts each request with a new nonce,
        // as a worker process serving many requests needs.
        [$first]  = $this->fetch('login');
        [$second] = $this->fetch('login');

        $this->assertNotSame($first, $second);
    }
}
