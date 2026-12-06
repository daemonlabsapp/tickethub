<?php

use App\Libraries\Mailer;
use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Sending through Microsoft Graph: the sendMail JSON payload, address
 * validation, and which transport a set of settings selects.
 *
 * @internal
 */
final class MailerGraphTest extends CIUnitTestCase
{
    public function testTextPayloadHasRecipientSubjectBodyAndSkipsSentItems(): void
    {
        $p = Mailer::graphPayload('jordan@example.com', 'Your ticket INC-1042', "Line one\nLine two", null, [], 'desk@example.com', 'Service Desk');

        $this->assertFalse($p['saveToSentItems']);
        $m = $p['message'];
        $this->assertSame('Your ticket INC-1042', $m['subject']);
        $this->assertSame(['contentType' => 'Text', 'content' => "Line one\nLine two"], $m['body']);
        $this->assertSame([['emailAddress' => ['address' => 'jordan@example.com']]], $m['toRecipients']);
        $this->assertSame(['emailAddress' => ['address' => 'desk@example.com', 'name' => 'Service Desk']], $m['from']);
        $this->assertArrayNotHasKey('ccRecipients', $m, 'no empty Cc list');
    }

    public function testHtmlMessageGoesOutAsHtml(): void
    {
        $p = Mailer::graphPayload('a@example.com', 'S', 'plain', '<p>Hello <b>there</b></p>', [], 'desk@example.com');

        $this->assertSame(['contentType' => 'HTML', 'content' => '<p>Hello <b>there</b></p>'], $p['message']['body']);
        $this->assertSame(['address' => 'desk@example.com'], $p['message']['from']['emailAddress'], 'a blank From name is left out');
    }

    public function testCcIsTrimmedDeduplicatedAndNeverRepeatsTheRecipient(): void
    {
        $p = Mailer::graphPayload(' a@example.com ', 'S', 'b', null, ['b@example.com', 'B@example.com', 'A@EXAMPLE.com', ' c@example.com'], 'desk@example.com');

        $this->assertSame([['emailAddress' => ['address' => 'a@example.com']]], $p['message']['toRecipients']);
        $this->assertSame([
            ['emailAddress' => ['address' => 'b@example.com']],
            ['emailAddress' => ['address' => 'c@example.com']],
        ], $p['message']['ccRecipients']);
    }

    public function testSubjectAndFromNameCannotCarryLineBreaks(): void
    {
        $p = Mailer::graphPayload('a@example.com', "Hello\r\nBcc: evil@example.com", 'b', null, [], 'desk@example.com', "Desk\nX-Evil: 1");

        $this->assertSame('Hello Bcc: evil@example.com', $p['message']['subject']);
        $this->assertSame('Desk X-Evil: 1', $p['message']['from']['emailAddress']['name']);
    }

    public function testJsonKeepsQuotesMarkupAndUnicodeIntact(): void
    {
        $subject = 'Café "printer" \\ <script>alert(1)</script> – done';
        $html    = '<a href="https://example.com/?a=1&b=2">link</a> “quoted”';
        $json    = Mailer::graphJson(Mailer::graphPayload('a@example.com', $subject, 'x', $html, [], 'desk@example.com'));

        $back = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($subject, $back['message']['subject']);
        $this->assertSame($html, $back['message']['body']['content']);
        $this->assertFalse($back['saveToSentItems']);
    }

    public function testInvalidUtf8IsSubstitutedNotFatal(): void
    {
        $json = Mailer::graphJson(Mailer::graphPayload('a@example.com', "bad \xC3\x28 byte", 'x', null, [], 'desk@example.com'));

        $this->assertIsArray(json_decode($json, true));
    }

    /**
     * @return iterable<string, array{string, list<string>, string, string}>
     */
    public static function invalidAddresses(): iterable
    {
        yield 'empty To'             => ['', [], 'desk@example.com', 'Invalid recipient'];
        yield 'To with display name' => ['Jordan <jordan@example.com>', [], 'desk@example.com', 'Invalid recipient'];
        yield 'two To addresses'     => ['a@example.com, b@example.com', [], 'desk@example.com', 'Invalid recipient'];
        yield 'header injection'     => ["a@example.com\r\nBcc: x@example.com", [], 'desk@example.com', 'Invalid recipient'];
        yield 'bad Cc'               => ['a@example.com', ['b@example.com', 'not-an-address'], 'desk@example.com', 'Invalid Cc'];
        yield 'blank Cc'             => ['a@example.com', [''], 'desk@example.com', 'Invalid Cc'];
        yield 'non-string Cc'        => ['a@example.com', [['x@example.com']], 'desk@example.com', 'Invalid Cc'];
        yield 'bad From'             => ['a@example.com', [], 'desk', 'Invalid From'];
    }

    #[DataProvider('invalidAddresses')]
    public function testInvalidAddressesAreRejected(string $to, array $cc, string $from, string $expected): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expected);

        Mailer::graphPayload($to, 'S', 'b', null, $cc, $from);
    }

    public function testRejectedAddressIsQuotedWithoutControlCharacters(): void
    {
        try {
            Mailer::normaliseRecipients("x\r\ny", []);
            $this->fail('expected an exception');
        } catch (InvalidArgumentException $e) {
            $this->assertStringNotContainsString("\n", $e->getMessage());
        }
    }

    public function testTransportSelection(): void
    {
        $this->assertSame('smtp', Mailer::transportFor([]), 'unset means SMTP, the behaviour before Graph');
        $this->assertSame('smtp', Mailer::transportFor(['mail_transport' => 'smtp']));
        $this->assertSame('smtp', Mailer::transportFor(['mail_transport' => 'GRAPH ']), 'only the exact value selects Graph');
        $this->assertSame('smtp', Mailer::transportFor(['mail_transport' => 'sendmail']));
        $this->assertSame('graph', Mailer::transportFor(['mail_transport' => 'graph']));
    }

    public function testConfiguredDependsOnTheTransport(): void
    {
        $entra = ['azure_tenant_id' => '11111111-2222-3333-4444-555555555555', 'azure_client_id' => 'cid', 'azure_client_secret' => 'sec'];

        $this->assertFalse(Mailer::configuredFor(['mail_host' => 'smtp.example.com']), 'switched off');
        $this->assertTrue(Mailer::configuredFor(['mail_enabled' => '1', 'mail_host' => 'smtp.example.com']));
        $this->assertFalse(Mailer::configuredFor(['mail_enabled' => '1', 'mail_host' => '']));

        $graph = ['mail_enabled' => '1', 'mail_transport' => 'graph', 'mail_host' => '', 'mail_from_email' => 'desk@example.com'];
        $this->assertTrue(Mailer::configuredFor($graph + $entra), 'Graph needs no SMTP host');
        $this->assertFalse(Mailer::configuredFor($graph), 'Graph needs the Entra app registration');
        $this->assertFalse(Mailer::configuredFor(['azure_client_secret' => ''] + $graph + $entra));
        $this->assertFalse(Mailer::configuredFor(['mail_from_email' => ''] + $graph + $entra), 'Graph needs a From mailbox');
        $this->assertFalse(Mailer::configuredFor(['mail_from_email' => 'desk'] + $graph + $entra));
        $this->assertFalse(Mailer::configuredFor(['mail_enabled' => '0'] + $graph + $entra));
    }
}
