<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\EnvFile;
use App\Libraries\PasswordFailures;
use App\Libraries\RememberMe;
use App\Libraries\Settings;
use App\Libraries\Totp;
use RuntimeException;
use Tests\Support\ApiRequests;
use Tests\Support\FeatureTestCase;

/**
 * Sign-in, sessions, tokens and rendering, after the December 2026 security audit:
 *  - password failures are counted atomically (SEC-011);
 *  - sessions and remember-me cookies end, admin changes need a recent
 *    sign-in, 2FA needs the password to turn on, a TOTP code works once (SEC-017);
 *  - LDAP is encrypted unless chosen otherwise (SEC-018);
 *  - tokens die with a role change, always expire, and requester tokens see
 *    no organization notes (SEC-019);
 *  - open sign-up on an identity provider is off unless chosen (SEC-029);
 *  - small fixes: language by GET, search wildcards, redirects (SEC-030);
 *  - the entrypoint's .env writer refuses symlinks (SEC-013);
 *  - only this site's images and no "//host" links in sanitized HTML,
 *    no stash markers in Markdown (SEC-016, SEC-021);
 *  - anonymising removes Cc rows (SEC-020); the audit trail records the
 *    address (SEC-025); webhooks report private targets (SEC-024).
 *
 * Fixtures (TicketHubSeeder): Maya id 1 Administrator; Devin id 2 Agent;
 * Jordan id 7 Requester. Every seeded password is "password".
 *
 * @internal
 */
final class AuditHardeningTest extends FeatureTestCase
{
    use ApiRequests;

    // ------------------------------------------------------------ SEC-011

    public function testPasswordFailuresAreReservedOneAtATime(): void
    {
        $email = 'reserve-' . bin2hex(random_bytes(3)) . '@example.test';
        PasswordFailures::clear($email);

        for ($i = 0; $i < PasswordFailures::LIMIT; $i++) {
            $this->assertTrue(PasswordFailures::reserve($email), 'attempt ' . ($i + 1) . ' is allowed');
        }
        $this->assertFalse(PasswordFailures::reserve($email), 'the next one is refused');
        $this->assertTrue(PasswordFailures::locked($email));
        PasswordFailures::clear($email);
    }

    // ------------------------------------------------------------ SEC-017

    public function testAdminChangesNeedARecentSignIn(): void
    {
        $stale  = ['auth_at' => time() - 3600] + $this->sessionFor(1);
        $before = $this->db->table('api_tokens')->countAllResults();

        $this->postForm('app/admin/tokens', ['name' => 'ci', 'user_id' => 1], $stale)->assertRedirectTo('/account/confirm');
        $this->assertSame($before, $this->db->table('api_tokens')->countAllResults(), 'nothing was created');

        // Confirming with the password opens the window again...
        $page = $this->withSession($stale)->get('account/confirm');
        $page->assertOK();
        $page->assertSee('name="password"');
        $this->postForm('account/confirm', ['password' => 'wrong'], $stale)->assertRedirectTo('/account/confirm');
        $ok = $this->postForm('account/confirm', ['password' => 'password'], $stale + ['stepup_return' => '/app/admin/integrations']);
        $ok->assertRedirectTo('/app/admin/integrations');
        $ok->assertSessionHas('auth_at');

        // ...and an offsite return address is never followed.
        $this->postForm('account/confirm', ['password' => 'password'], $stale + ['stepup_return' => '//evil.test/'])->assertRedirectTo('/');

        // A fresh sign-in goes straight through.
        $this->postForm('app/admin/tokens', ['name' => 'ci', 'user_id' => 1], $this->sessionFor(1))->assertRedirectTo('/app/admin/integrations');
        $this->assertSame($before + 1, $this->db->table('api_tokens')->countAllResults());
    }

    public function testSessionsEndAfterSevenDays(): void
    {
        $old = ['login_at' => time() - 8 * 86400] + $this->sessionFor(2);
        $this->withSession($old)->get('app/dashboard')->assertRedirectTo('/login?signed_out=1');

        $this->withSession($this->sessionFor(2))->get('app/dashboard')->assertOK();
    }

    public function testRememberMeLastsLessForStaffAndDirectorySignIns(): void
    {
        $this->assertSame(RememberMe::STAFF_LIFETIME, RememberMe::lifetimeFor(['role' => 'Agent', 'auth_provider' => 'local']));
        $this->assertSame(RememberMe::EXTERNAL_LIFETIME, RememberMe::lifetimeFor(['role' => 'Requester', 'auth_provider' => 'ldap']));
        $this->assertSame(RememberMe::EXTERNAL_LIFETIME, RememberMe::lifetimeFor(['role' => 'Administrator', 'auth_provider' => 'oidc']));
        $this->assertSame(RememberMe::LIFETIME, RememberMe::lifetimeFor(['role' => 'Requester', 'auth_provider' => 'local']));
    }

    public function testATwoFactorCodeWorksOnlyOnce(): void
    {
        $secret = Totp::generateSecret();
        $this->db->table('users')->where('id', 7)->update(['totp_secret' => $secret, 'totp_last_step' => null]);
        $user = $this->db->table('users')->where('id', 7)->get()->getRowArray();
        $code = Totp::code($secret);

        $this->assertTrue(Totp::verifyOnce($user, $code));
        $this->assertFalse(Totp::verifyOnce($user, $code), 'the same code is refused the second time');
    }

    // ------------------------------------------------------------ SEC-018

    public function testLdapIsEncryptedUnlessChosenOtherwise(): void
    {
        $this->postForm('app/admin/identity/ldap', ['ldap_host' => 'dc.example.test'], $this->sessionFor(1));
        $this->assertSame('starttls', Settings::get('ldap_encryption'));

        $this->postForm('app/admin/identity/ldap', ['ldap_host' => 'dc.example.test', 'ldap_encryption' => 'none', 'ldap_enabled' => '1'], $this->sessionFor(1));
        $this->assertSame('none', Settings::get('ldap_encryption'));
        $this->seeInDatabase('audit_log', ['action' => 'admin.ldap_unencrypted']);
    }

    // ------------------------------------------------------------ SEC-019

    public function testATokenStopsWorkingWhenItsPersonsRoleChanges(): void
    {
        $plain = $this->token(2);
        $id    = $this->tokenId($plain);
        $this->db->table('api_tokens')->where('id', $id)->update(['issued_role' => 'Agent']);
        $this->api($plain)->get('api/tickets')->assertStatus(200);

        $this->db->table('users')->where('id', 2)->update(['role' => 'Requester']);
        $this->assertApiError($this->api($plain)->get('api/tickets'), 401, 'Invalid or revoked token');
        $this->assertNotNull($this->db->table('api_tokens')->where('id', $id)->get()->getRow()->revoked_at, 'revoked for good');

        // Back to Agent: the token stays revoked.
        $this->db->table('users')->where('id', 2)->update(['role' => 'Agent']);
        $this->assertApiError($this->api($plain)->get('api/tickets'), 401, 'Invalid or revoked token');
    }

    public function testEveryNewTokenExpires(): void
    {
        $this->postForm('app/admin/tokens', ['name' => 'no expiry given', 'user_id' => 1], $this->sessionFor(1));
        $row = $this->db->table('api_tokens')->where('name', 'no expiry given')->get()->getRowArray();
        $this->assertNotNull($row['expires_at']);
        $this->assertEqualsWithDelta(time() + 90 * 86400, strtotime($row['expires_at']), 120);
        $this->assertSame('Administrator', $row['issued_role']);

        $this->postForm('app/admin/tokens', ['name' => 'ten years', 'user_id' => 1, 'expires_days' => '3650'], $this->sessionFor(1));
        $this->dontSeeInDatabase('api_tokens', ['name' => 'ten years']);
    }

    public function testRequesterTokensDoNotSeeOrganizationNotes(): void
    {
        $this->db->table('organizations')->insert(['name' => 'Notes Ltd', 'notes' => 'Slow payer, escalate to finance', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $org = (int) $this->db->insertID();
        $this->db->table('users')->where('id', 7)->update(['org_id' => $org]);

        $mine = $this->body($this->api($this->token(7))->get('api/organizations/' . $org));
        $this->assertNull($mine['data']['notes'] ?? $mine['notes'] ?? null);
        $staff = $this->body($this->api($this->token(1))->get('api/organizations/' . $org));
        $this->assertSame('Slow payer, escalate to finance', $staff['data']['notes'] ?? $staff['notes'] ?? null);
    }

    // ------------------------------------------------------------ SEC-029

    public function testOpenSignUpIsOffUnlessChosenAndWarnedAbout(): void
    {
        $this->db->table('settings')->whereIn('skey', ['oidc_autoprovision', 'oidc_allowed_domains'])->delete();
        Settings::flush();
        $this->assertNotSame('1', Settings::get('oidc_autoprovision', '0'));

        $this->postForm('app/admin/identity/oidc', ['oidc_enabled' => '1', 'oidc_issuer' => 'https://accounts.example.test', 'oidc_autoprovision' => '1'], $this->sessionFor(1));
        $this->seeInDatabase('audit_log', ['action' => 'settings.oidc_open_signup']);
    }

    // ------------------------------------------------------------ SEC-030

    public function testALanguageLinkFromAnotherSiteDoesNotChangeTheSavedLanguage(): void
    {
        $this->db->table('users')->where('id', 2)->update(['locale' => null]);

        $this->withHeaders(['Sec-Fetch-Site' => 'cross-site'])->withSession($this->sessionFor(2))->get('app/dashboard?lang=fr');
        $this->assertNull($this->db->table('users')->where('id', 2)->get()->getRow()->locale);

        $this->withHeaders(['Sec-Fetch-Site' => 'same-origin'])->withSession($this->sessionFor(2))->get('app/dashboard?lang=fr');
        $this->assertSame('fr', $this->db->table('users')->where('id', 2)->get()->getRow()->locale);
    }

    public function testSearchWildcardsMatchLiterally(): void
    {
        $all  = $this->body($this->api($this->token(1))->get('api/users'));
        $none = $this->body($this->api($this->token(1))->get('api/users?q=' . rawurlencode('%')));
        $this->assertGreaterThan(0, count($all['data']));
        $this->assertCount(0, $none['data'], 'a "%" is a percent sign, not "anything"');
    }

    public function testNotificationLinksOnlyLeadToThisSite(): void
    {
        $host = (string) parse_url(site_url('/'), PHP_URL_HOST);
        $this->db->table('notifications')->insert(['user_id' => 2, 'kind' => 'reply', 'title' => 'x', 'body' => '', 'url' => 'http://' . $host . '.evil.test/', 'read_at' => null, 'created_at' => date('Y-m-d H:i:s')]);
        $id = (int) $this->db->insertID();

        $result = $this->postForm('app/notifications/' . $id . '/read', [], $this->sessionFor(2));
        $this->assertStringNotContainsString('evil.test', (string) $result->response()->getHeaderLine('Location'));
    }

    // ------------------------------------------------------------ SEC-013

    public function testTheEnvWriterRefusesASymlink(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'th-env-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $real = $dir . DIRECTORY_SEPARATOR . 'secret';
        $link = $dir . DIRECTORY_SEPARATOR . '.env';
        file_put_contents($real, "root:x:0:0\n");
        if (! @symlink($real, $link)) {
            unlink($real);
            rmdir($dir);
            $this->markTestSkipped('This system does not let the test create a symbolic link.');
        }

        try {
            $this->expectException(RuntimeException::class);
            EnvFile::open($link, followLink: false);
        } finally {
            $this->assertSame("root:x:0:0\n", file_get_contents($real), 'the target is untouched');
            @unlink($link);
            @unlink($real);
            @rmdir($dir);
        }
    }

    // ------------------------------------------------------- SEC-016, SEC-021

    public function testSanitizedHtmlKeepsOnlyThisSitesImagesAndNoProtocolRelativeLinks(): void
    {
        helper('tickethub');
        $clean = th_sanitize_html('<p><img src="https://tracker.example.test/p.png" alt="logo">'
            . '<img src="/files/0123456789abcdef0123456789abcdef.png" alt="ours">'
            . '<a href="//evil.test/login">a</a><a href="/\\evil.test">b</a><a href="https://example.com/">c</a></p>');

        $this->assertStringNotContainsString('tracker.example.test', $clean);
        $this->assertStringContainsString('logo', $clean, 'the alt text stays');
        $this->assertStringContainsString('src="/files/0123456789abcdef0123456789abcdef.png"', $clean);
        $this->assertStringNotContainsString('evil.test', $clean);
        $this->assertStringContainsString('href="https://example.com/"', $clean);
    }

    public function testMarkdownIgnoresTypedStashMarkers(): void
    {
        helper('tickethub');
        $html = th_markdown("`code` and \x1A0\x1A here [x](https://example.com)");

        $this->assertStringNotContainsString("\x1A", $html);
        $this->assertSame(1, substr_count($html, '<code>'), 'the marker did not splice the code fragment in again');
    }

    // ------------------------------------------------------- SEC-020, 024, 025

    public function testAnonymisingRemovesThePersonsCcRows(): void
    {
        $t = $this->db->table('tickets')->where('code', 'INC-2097')->get()->getRowArray();
        $this->db->table('ticket_cc')->insert(['ticket_id' => $t['id'], 'email' => 'jordan.whitfield@tickethub.co', 'user_id' => 7, 'created_at' => date('Y-m-d H:i:s')]);

        $this->postForm('app/admin/people/7/anonymize', [], $this->sessionFor(1));

        $this->assertSame('deleted-7@invalid', $this->db->table('users')->where('id', 7)->get()->getRow()->email);
        $this->dontSeeInDatabase('ticket_cc', ['user_id' => 7]);
    }

    public function testTheAuditTrailRecordsWhereAnActionCameFrom(): void
    {
        $this->postForm('app/admin/tokens', ['name' => 'traced', 'user_id' => 1], $this->sessionFor(1));
        $row = $this->db->table('audit_log')->where('action', 'admin.api_token_created')->orderBy('id', 'DESC')->get()->getRowArray();

        $this->assertNotEmpty($row['ip']);
    }

    public function testAPrivateWebhookTargetIsMarkedPrivate(): void
    {
        helper('tickethub');
        Settings::set('outbound_allow_private', '1');

        $target = th_outbound_resolve('http://10.20.30.40/hook');
        $this->assertTrue($target['private'] ?? false);
        $this->assertFalse(th_outbound_resolve('https://93.184.215.14/hook')['private'] ?? true);
    }
}
