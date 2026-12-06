<?php

use App\Libraries\SsoErrors;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * An identity provider's ?error=…&error_description=… is link-controlled, so
 * the login page only ever shows a fixed sentence chosen from the code.
 *
 * @internal
 */
final class SsoErrorsTest extends CIUnitTestCase
{
    public function testUnknownCodeGetsTheFixedFallback(): void
    {
        $this->assertSame(
            'Microsoft sign-in was cancelled or failed. Try again, or contact your administrator.',
            SsoErrors::message('Microsoft sign-in', 'Your account is suspended - call +1 555 0100 to restore it'),
        );
        $this->assertSame(
            'Microsoft sign-in was cancelled or failed. Try again, or contact your administrator.',
            SsoErrors::message('Microsoft sign-in', ''),
        );
    }

    public function testWellKnownCodesMapToFixedSentences(): void
    {
        $this->assertStringContainsString('was cancelled', SsoErrors::message('Single sign-on', 'access_denied'));
        $this->assertStringContainsString('approve TicketHub', SsoErrors::message('Single sign-on', ' CONSENT_REQUIRED '));
        $this->assertSame(
            SsoErrors::message('Single sign-on', 'login_required'),
            SsoErrors::message('Single sign-on', 'interaction_required'),
        );
        $this->assertStringContainsString('temporarily unavailable', SsoErrors::message('Single sign-on', 'temporarily_unavailable'));
        $this->assertStringContainsString('not set up correctly', SsoErrors::message('Single sign-on', 'unauthorized_client'));
    }

    public function testMessageNeverEchoesTheCode(): void
    {
        $crafted = 'access_denied<script>alert(1)</script>';
        $this->assertStringNotContainsString('script', SsoErrors::message('Single sign-on', $crafted));
    }

    public function testForLogStripsControlCharactersAndTruncates(): void
    {
        $this->assertSame('line one line two', SsoErrors::forLog("line one\r\nline two"));
        $this->assertSame('a b', SsoErrors::forLog("a\x1b\u{202E}b"));
        $this->assertSame('ok', SsoErrors::forLog("\0ok\t"));
        $this->assertSame(str_repeat('x', 10) . '…', SsoErrors::forLog(str_repeat('x', 50), 10));
        $this->assertSame('é', SsoErrors::forLog("\xC3\xA9"));
        $this->assertTrue(mb_check_encoding(SsoErrors::forLog("bad\xFFbyte"), 'UTF-8'));
    }
}
