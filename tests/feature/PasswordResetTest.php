<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\GraphToken;
use App\Libraries\Mailer;
use App\Libraries\Settings;
use Tests\Support\FeatureTestCase;

/**
 * Forgotten password, end to end: /forgot mails a one-hour, single-use link,
 * /reset/<token> sets the new password, and nothing about the response tells
 * a stranger whether an address has an account.
 *
 * Mail goes over Microsoft Graph with the HTTP side captured: nothing leaves
 * the machine, and the test reads the link out of the message like a user.
 *
 * @internal
 */
final class PasswordResetTest extends FeatureTestCase
{
    private const JORDAN       = 'jordan.whitfield@tickethub.co';
    private const NEW_PASSWORD = 'Copper-Kettle-Lantern-7';

    /**
     * @var list<array{to: string, subject: string, body: string}>
     */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sent = [];
        Settings::saveMany([
            'mail_enabled'    => '1', 'mail_transport' => 'graph', 'mail_host' => '', 'mail_from_email' => 'desk@tickethub.co',
            'mail_from_name'  => 'TicketHub Desk', 'azure_tenant_id' => '11111111-2222-3333-4444-555555555555',
            'azure_client_id' => 'client-id', 'azure_client_secret' => 'client-secret',
        ]);
        GraphToken::flush();
        GraphToken::$fetcher = static fn (): array => ['status' => 200, 'body' => json_encode(['access_token' => 'tok', 'expires_in' => 3600])];
        Mailer::$graphSender = function (string $url, array $headers, string $json): array {
            $m            = json_decode($json, true)['message'];
            $this->sent[] = ['to' => $m['toRecipients'][0]['emailAddress']['address'], 'subject' => $m['subject'], 'body' => $m['body']['content']];

            return ['status' => 202, 'body' => ''];
        };
    }

    protected function tearDown(): void
    {
        Mailer::$graphSender = null;
        GraphToken::$fetcher = null;
        GraphToken::flush();
        parent::tearDown();
    }

    /**
     * Ask for a reset and return the token from the emailed link.
     */
    private function requestReset(string $email = self::JORDAN): string
    {
        $this->postForm('forgot', ['email' => $email])->assertRedirectTo('/forgot');
        $this->assertNotEmpty($this->sent, 'a reset email was sent');
        $mail = end($this->sent);
        $this->assertMatchesRegularExpression('~/reset/([a-f0-9]{48})~', $mail['body']);
        preg_match('~/reset/([a-f0-9]{48})~', $mail['body'], $m);

        return $m[1];
    }

    private function jordan(): array
    {
        return $this->userByEmail(self::JORDAN);
    }

    private function signIn(string $password): string
    {
        $result = $this->withSession([])->postForm('login', ['email' => self::JORDAN, 'password' => $password]);

        return (string) $result->getRedirectUrl();
    }

    public function testTheFormRenders(): void
    {
        $result = $this->get('forgot');
        $result->assertOK();
        $body = $result->response()->getBody();
        $this->assertStringContainsString('name="email"', $body);
    }

    public function testRequestStoresOnlyAHashOfTheTokenAndMailsTheLink(): void
    {
        $token = $this->requestReset();

        $this->assertCount(1, $this->sent);
        $this->assertSame(self::JORDAN, $this->sent[0]['to']);
        $row = $this->db->table('password_resets')->where('email', self::JORDAN)->get()->getRowArray();
        $this->assertNotNull($row);
        $this->assertSame(hash('sha256', $token), $row['token_hash'], 'the database holds the hash, never the token');
        $this->assertEqualsWithDelta(time() + 3600, strtotime($row['expires_at']), 30, 'valid for an hour');
        $this->seeInDatabase('audit_log', ['action' => 'password.reset_requested', 'user_id' => $this->jordan()['id']]);
    }

    public function testAnUnknownAddressGetsTheSameAnswerAndNothingHappens(): void
    {
        $known = $this->postForm('forgot', ['email' => self::JORDAN]);
        $known->assertRedirectTo('/forgot');
        $knownFlash = (string) $_SESSION['sent'];

        $this->sent = [];
        $unknown    = $this->withSession([])->postForm('forgot', ['email' => 'nobody@tickethub.co']);
        $unknown->assertRedirectTo('/forgot');
        $unknownFlash = (string) $_SESSION['sent'];

        $this->assertSame(
            str_replace(self::JORDAN, '<email>', $knownFlash),
            str_replace('nobody@tickethub.co', '<email>', $unknownFlash),
            'the message only repeats the typed address',
        );
        $this->assertSame([], $this->sent);
        $this->dontSeeInDatabase('password_resets', ['email' => 'nobody@tickethub.co']);
    }

    public function testTheLinkSetsANewPasswordOnceAndSignsOutOldSessions(): void
    {
        $before = $this->jordan();
        $token  = $this->requestReset();

        $page = $this->withSession([])->get('reset/' . $token);
        $page->assertOK();
        $this->assertStringContainsString('name="password"', $page->response()->getBody());

        $this->withSession([])->postForm('reset/' . $token, ['password' => self::NEW_PASSWORD, 'confirm' => self::NEW_PASSWORD])
            ->assertRedirectTo('/login');

        $after = $this->jordan();
        $this->assertTrue(password_verify(self::NEW_PASSWORD, $after['password_hash']));
        $this->assertFalse(password_verify('password', $after['password_hash']));
        $this->assertSame((int) $before['session_epoch'] + 1, (int) $after['session_epoch']);
        $this->dontSeeInDatabase('password_resets', ['email' => self::JORDAN]);
        $this->seeInDatabase('audit_log', ['action' => 'password.reset_completed', 'detail' => self::JORDAN]);

        // The new password signs in; the old one no longer does.
        $this->assertStringEndsWith('/portal', $this->signIn(self::NEW_PASSWORD));
        $this->assertStringEndsWith('/login', $this->signIn('password'));

        // Single use: the same link is now dead, for viewing and for posting.
        $this->withSession([])->get('reset/' . $token)->assertRedirectTo('/forgot');
        $this->withSession([])->postForm('reset/' . $token, ['password' => 'Another-Long-Phrase-9', 'confirm' => 'Another-Long-Phrase-9'])
            ->assertRedirectTo('/forgot');
        $this->assertTrue(password_verify(self::NEW_PASSWORD, $this->jordan()['password_hash']));
    }

    public function testAnExpiredLinkDoesNothing(): void
    {
        $token = $this->requestReset();
        $this->db->table('password_resets')->where('email', self::JORDAN)->update(['expires_at' => date('Y-m-d H:i:s', time() - 1)]);

        $this->withSession([])->get('reset/' . $token)->assertRedirectTo('/forgot');
        $this->withSession([])->postForm('reset/' . $token, ['password' => self::NEW_PASSWORD, 'confirm' => self::NEW_PASSWORD])
            ->assertRedirectTo('/forgot');
        $this->assertTrue(password_verify('password', $this->jordan()['password_hash']));
    }

    public function testAMadeUpTokenIsRefused(): void
    {
        $this->get('reset/' . str_repeat('ab', 24))->assertRedirectTo('/forgot');
    }

    public function testAWeakOrMismatchedPasswordKeepsTheLinkUsable(): void
    {
        $token = $this->requestReset();

        $this->withSession([])->postForm('reset/' . $token, ['password' => 'short', 'confirm' => 'short'])
            ->assertRedirectTo('/reset/' . $token);
        $this->withSession([])->postForm('reset/' . $token, ['password' => self::NEW_PASSWORD, 'confirm' => self::NEW_PASSWORD . 'x'])
            ->assertRedirectTo('/reset/' . $token);

        $this->assertTrue(password_verify('password', $this->jordan()['password_hash']), 'unchanged');
        $this->seeInDatabase('password_resets', ['token_hash' => hash('sha256', $token)]);
    }

    public function testANewRequestReplacesTheEarlierLink(): void
    {
        $first  = $this->requestReset();
        $second = $this->requestReset();

        $this->assertNotSame($first, $second);
        $this->withSession([])->get('reset/' . $first)->assertRedirectTo('/forgot');
        $this->withSession([])->get('reset/' . $second)->assertOK();
    }

    public function testSingleSignOnAccountsNeverGetALocalPasswordByEmail(): void
    {
        $this->db->table('users')->where('email', self::JORDAN)->update(['auth_provider' => 'azure']);

        $this->postForm('forgot', ['email' => self::JORDAN])->assertRedirectTo('/forgot');

        $this->assertSame([], $this->sent);
        $this->dontSeeInDatabase('password_resets', ['email' => self::JORDAN]);
        $this->seeInDatabase('audit_log', ['action' => 'password.reset_refused_sso']);
    }

    public function testWithoutEmailSetUpNothingIsStored(): void
    {
        Settings::set('mail_enabled', '0');

        $this->postForm('forgot', ['email' => self::JORDAN])->assertRedirectTo('/forgot');

        $this->dontSeeInDatabase('password_resets', ['email' => self::JORDAN]);
        $this->assertSame([], $this->sent);
    }
}
