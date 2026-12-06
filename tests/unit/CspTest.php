<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Filters\SecurityHeaders;
use App\Libraries\Csp;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * App\Libraries\Csp and the policy App\Filters\SecurityHeaders sends: one
 * unguessable nonce per request, used everywhere in that request, and a
 * script-src that allows nothing else inline.
 *
 * @internal
 */
final class CspTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Csp::reset();
    }

    protected function tearDown(): void
    {
        Csp::reset();
        parent::tearDown();
    }

    public function testTheNonceIsStableWithinARequest(): void
    {
        $this->assertSame(Csp::nonce(), Csp::nonce());
        $this->assertSame(' nonce="' . Csp::nonce() . '"', Csp::attr());
    }

    public function testEachRequestGetsAFreshUnguessableNonce(): void
    {
        $seen = [];

        for ($i = 0; $i < 50; $i++) {
            Csp::reset();
            $nonce = Csp::nonce();
            // 18 random bytes, base64url without padding: 24 characters, 144 bits.
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{24}$/', $nonce);
            $seen[$nonce] = true;
        }
        $this->assertCount(50, $seen, 'no nonce repeats');
    }

    public function testThePolicyAllowsOnlyThisRequestsNonceForInlineScripts(): void
    {
        $policy = SecurityHeaders::policy();
        $nonce  = Csp::nonce();

        // Tests run as "testing", which gets the production policy.
        $this->assertStringContainsString("script-src 'self' 'nonce-" . $nonce . "';", $policy);
        $this->assertStringContainsString("script-src-attr 'none'", $policy);
        $this->assertStringNotContainsString('unsafe-inline\'; script', $policy);
        $this->assertStringNotContainsString("'unsafe-eval'", $policy);

        foreach (["default-src 'self'", "object-src 'none'", "base-uri 'self'", "form-action 'self'", "frame-ancestors 'self'"] as $directive) {
            $this->assertStringContainsString($directive, $policy);
        }
    }

    public function testThePolicyFollowsTheNonceAfterAReset(): void
    {
        $first = SecurityHeaders::policy();
        Csp::reset();
        $second = SecurityHeaders::policy();

        $this->assertNotSame($first, $second);
        $this->assertStringContainsString("'nonce-" . Csp::nonce() . "'", $second);
    }
}
