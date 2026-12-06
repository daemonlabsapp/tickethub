<?php

use App\Libraries\ImapMail;
use App\Libraries\Mail\MimeMessage;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Which Authentication-Results header IMAP intake trusts. It grants staff
 * powers by email, and a sender can write one into their own message.
 *
 * @internal
 */
final class ImapMailHeadersTest extends CIUnitTestCase
{
    public function testAuthservIdIsTheFirstToken(): void
    {
        $this->assertSame('mx.google.com', ImapMail::authservId('mx.google.com; dkim=pass header.i=@example.com'));
        $this->assertSame('mx.example.net', ImapMail::authservId(' (comment) mx.example.net 1; spf=pass'));
        $this->assertSame('', ImapMail::authservId('; dmarc=pass'));
    }

    public function testOnlyTheTrustedServersHeaderIsPassedOn(): void
    {
        // The sender planted a header claiming dmarc=pass; the provider's own says fail.
        $raw = "Authentication-Results: mx.google.com; dmarc=fail header.from=example.com\n"
            . "Received: from attacker\n"
            . "Authentication-Results: mx.google.com.attacker.example; dmarc=pass\n"
            . "Authentication-Results: other.example; dmarc=pass\n"
            . "Auto-Submitted: auto-replied\n"
            . "X-MS-Exchange-Organization-AuthAs: Internal\n"
            . "From: agent@example.com\n\nhi";
        $m = MimeMessage::parse($raw);

        $h = ImapMail::headerMap($m, 'mx.google.com');
        $this->assertSame('mx.google.com; dmarc=fail header.from=example.com', $h['authentication-results']);
        $this->assertSame('auto-replied', $h['auto-submitted'], 'the loop guard still sees auto-replies');
        $this->assertArrayNotHasKey('x-ms-exchange-organization-authas', $h, 'only meaningful on the Graph path');

        $this->assertArrayNotHasKey('authentication-results', ImapMail::headerMap($m, ''), 'no trusted server: no sender proof at all');
        $this->assertArrayNotHasKey('authentication-results', ImapMail::headerMap($m, 'mx.example.org'));
    }

    public function testAForgedHeaderBelowTheProvidersOwnIsIgnored(): void
    {
        $m = MimeMessage::parse("Authentication-Results: MX.Google.com; dmarc=pass\nAuthentication-Results: mx.google.com; dmarc=fail\nFrom: a@example.com\n\nx");
        $this->assertSame('MX.Google.com; dmarc=pass', ImapMail::headerMap($m, 'mx.google.com')['authentication-results'], 'topmost wins, case-insensitively');
    }
}
