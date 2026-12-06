<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\GraphToken;
use App\Libraries\Mailer;
use App\Libraries\Settings;
use Tests\Support\FeatureTestCase;

/**
 * Admin → Email settings: choosing SMTP or Microsoft 365 (Graph) for outgoing
 * mail, and the test email / Mailer::send() over Graph with scripted HTTP.
 *
 * Fixtures (TicketHubSeeder): Maya id 1 Administrator, Jordan id 7 Requester.
 *
 * @internal
 */
final class MailTransportTest extends FeatureTestCase
{
    /**
     * @var list<array{url: string, headers: array, json: array}>
     */
    private array $graphCalls = [];

    private int $tokenCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        GraphToken::flush();
        $this->graphCalls    = [];
        $this->tokenCalls    = 0;
        GraphToken::$fetcher = function (): array {
            $this->tokenCalls++;

            return ['status' => 200, 'body' => json_encode(['access_token' => 'tok-123', 'expires_in' => 3600])];
        };
        Mailer::$graphSender = function (string $url, array $headers, string $json): array {
            $this->graphCalls[] = ['url' => $url, 'headers' => $headers, 'json' => json_decode($json, true)];

            return ['status' => 202, 'body' => ''];
        };
    }

    protected function tearDown(): void
    {
        GraphToken::$fetcher = null;
        Mailer::$graphSender = null;
        GraphToken::flush();
        parent::tearDown();
    }

    private function graphSettings(): void
    {
        Settings::saveMany([
            'mail_enabled'    => '1', 'mail_transport' => 'graph', 'mail_host' => '', 'mail_from_email' => 'desk@tickethub.co',
            'mail_from_name'  => 'TicketHub Desk', 'azure_tenant_id' => '11111111-2222-3333-4444-555555555555',
            'azure_client_id' => 'client-id', 'azure_client_secret' => 'client-secret',
        ]);
    }

    private function saved(string $key): string
    {
        Settings::flush();

        return Settings::get($key);
    }

    public function testAdminCanChooseGraph(): void
    {
        $this->postForm('app/admin/mail', [
            'mail_enabled' => '1', 'mail_transport' => 'graph', 'mail_from_email' => 'desk@tickethub.co', 'mail_from_name' => 'Desk',
        ], $this->sessionFor(1))->assertRedirect();

        $this->assertSame('graph', $this->saved('mail_transport'));
        $this->assertSame('desk@tickethub.co', $this->saved('mail_from_email'));
        $this->assertSame('587', $this->saved('mail_port'), 'SMTP fields left blank fall back to their defaults');
        $this->assertSame(1, $this->db->table('audit_log')->like('detail', 'transport=graph')->countAllResults());
    }

    public function testUnknownTransportFallsBackToSmtp(): void
    {
        $this->postForm('app/admin/mail', [
            'mail_enabled' => '1', 'mail_transport' => 'sendmail', 'mail_host' => 'smtp.example.com', 'mail_port' => '99999',
        ], $this->sessionFor(1));

        $this->assertSame('smtp', $this->saved('mail_transport'));
        $this->assertSame('smtp.example.com', $this->saved('mail_host'));
        $this->assertSame('587', $this->saved('mail_port'), 'an out-of-range port is not stored');
    }

    public function testAnInvalidFromAddressSavesNothing(): void
    {
        $this->postForm('app/admin/mail', [
            'mail_enabled' => '1', 'mail_transport' => 'graph', 'mail_from_email' => "desk@tickethub.co\r\nBcc: x@evil.example",
        ], $this->sessionFor(1))->assertSessionHas('toast', ['msg' => 'The From address is not a valid email address — nothing was saved', 'kind' => 'warn']);

        $this->assertNotSame('graph', $this->saved('mail_transport'));
    }

    public function testAgentsCannotChangeEmailSettings(): void
    {
        $priya = $this->userByEmail('priya.raman@tickethub.co');
        $this->postForm('app/admin/mail', ['mail_transport' => 'graph'], $this->sessionFor((int) $priya['id']));

        $this->assertNotSame('graph', $this->saved('mail_transport'));
    }

    public function testTestEmailGoesThroughGraph(): void
    {
        $this->graphSettings();

        $this->postForm('app/admin/mail/test', [], $this->sessionFor(1))
            ->assertSessionHas('toast', ['msg' => 'Test email sent to maya.ortiz@tickethub.co through Microsoft Graph', 'kind' => 'ok']);

        $this->assertCount(1, $this->graphCalls);
        $call = $this->graphCalls[0];
        $this->assertSame('https://graph.microsoft.com/v1.0/users/desk%40tickethub.co/sendMail', $call['url']);
        $this->assertSame('Bearer tok-123', $call['headers']['Authorization']);
        $this->assertSame([['emailAddress' => ['address' => 'maya.ortiz@tickethub.co']]], $call['json']['message']['toRecipients']);
        $this->assertSame('TicketHub test email', $call['json']['message']['subject']);
        $this->assertFalse($call['json']['saveToSentItems']);
    }

    public function testTestEmailReportsGraphsErrorMessage(): void
    {
        $this->graphSettings();
        Mailer::$graphSender = static fn (): array => ['status' => 403, 'body' => json_encode(['error' => [
            'code'       => 'ErrorAccessDenied', 'message' => 'Access is denied. Check credentials and try again.',
            'innerError' => ['request-id' => 'abc'],
        ]])];

        $this->postForm('app/admin/mail/test', [], $this->sessionFor(1))->assertSessionHas('toast', [
            'msg'  => 'Test email through Microsoft Graph failed — ErrorAccessDenied: Access is denied. Check credentials and try again.',
            'kind' => 'bad',
        ]);
    }

    public function testTestEmailReportsATokenFailureWithoutTheSecret(): void
    {
        $this->graphSettings();
        GraphToken::$fetcher = static fn (): array => ['status' => 401, 'body' => json_encode([
            'error' => 'invalid_client', 'error_description' => "AADSTS7000215: Invalid client secret provided.\r\nTrace ID: 1",
        ])];

        $result = $this->postForm('app/admin/mail/test', [], $this->sessionFor(1));
        $result->assertSessionHas('toast', [
            'msg'  => 'Test email through Microsoft Graph failed — Could not get a Microsoft Graph token — invalid_client: AADSTS7000215: Invalid client secret provided.',
            'kind' => 'bad',
        ]);
        $this->assertSame([], $this->graphCalls);
    }

    public function testSendCopiesCcAndReusesTheToken(): void
    {
        $this->graphSettings();

        $this->assertTrue(Mailer::send('jordan.whitfield@tickethub.co', 'Update', 'Body', null, ['maya.ortiz@tickethub.co']));
        $this->assertTrue(Mailer::send('jordan.whitfield@tickethub.co', 'Update 2', 'Body', '<p>Body</p>'));

        $this->assertSame(1, $this->tokenCalls, 'one token per process while it is valid');
        $this->assertSame([['emailAddress' => ['address' => 'maya.ortiz@tickethub.co']]], $this->graphCalls[0]['json']['message']['ccRecipients']);
        $this->assertSame('HTML', $this->graphCalls[1]['json']['message']['body']['contentType']);
        $this->assertSame(['address' => 'desk@tickethub.co', 'name' => 'TicketHub Desk'], $this->graphCalls[0]['json']['message']['from']['emailAddress']);
    }

    public function testSendRefusesAnInvalidCcOnEitherTransport(): void
    {
        $this->graphSettings();
        $this->assertFalse(Mailer::send('jordan.whitfield@tickethub.co', 'S', 'B', null, ['nope']));
        $this->assertStringContainsString('Invalid Cc address', (string) Mailer::lastError());
        $this->assertSame([], $this->graphCalls);

        Settings::saveMany(['mail_transport' => 'smtp', 'mail_host' => 'smtp.invalid']);
        $this->assertFalse(Mailer::send('jordan.whitfield@tickethub.co', 'S', 'B', null, ['nope']));
        $this->assertStringContainsString('Invalid Cc address', (string) Mailer::lastError(), 'rejected before any SMTP connection');
    }
}
