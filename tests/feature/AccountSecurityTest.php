<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\Totp;
use Tests\Support\FeatureTestCase;

/**
 * December audit, low findings: sessions that must end when an account's
 * security changes, API tokens that act as another administrator, and what
 * a requester's API token can see.
 *
 * @internal
 */
final class AccountSecurityTest extends FeatureTestCase
{
    private const ADMIN_EMAIL     = 'maya.ortiz@tickethub.co';
    private const AGENT_EMAIL     = 'devin.park@tickethub.co';
    private const REQUESTER_EMAIL = 'jordan.whitfield@tickethub.co';

    private function epoch(int $userId): int
    {
        return (int) $this->db->table('users')->select('session_epoch')->where('id', $userId)->get()->getRow()->session_epoch;
    }

    private function giveRememberToken(int $userId): void
    {
        $this->db->table('users')->where('id', $userId)->update([
            'remember_selector' => 'sel' . $userId, 'remember_validator' => hash('sha256', 'v'),
            'remember_expires'  => date('Y-m-d H:i:s', time() + 86400),
        ]);
    }

    private function rememberSelector(int $userId): ?string
    {
        return $this->db->table('users')->select('remember_selector')->where('id', $userId)->get()->getRow()->remember_selector;
    }

    public function testPasswordChangeChecksTheStoredPassword(): void
    {
        $id     = (int) $this->userByEmail(self::AGENT_EMAIL)['id'];
        $before = $this->db->table('users')->where('id', $id)->get()->getRow()->password_hash;

        $this->postForm('account/password', ['current' => 'password', 'password' => 'Quiet-Lantern-Orbit-84', 'confirm' => 'Quiet-Lantern-Orbit-84'], $this->sessionFor($id))
            ->assertRedirectTo('/app/dashboard');

        $after = $this->db->table('users')->where('id', $id)->get()->getRow()->password_hash;
        $this->assertNotSame($before, $after);
        $this->assertTrue(password_verify('Quiet-Lantern-Orbit-84', $after));
    }

    public function testTwoFactorTurnsOffWithThePasswordOrACode(): void
    {
        $agent  = (int) $this->userByEmail(self::AGENT_EMAIL)['id'];
        $secret = Totp::generateSecret();
        $on     = ['totp_secret' => Totp::encryptSecret($secret), 'totp_enabled_at' => date('Y-m-d H:i:s'), 'totp_recovery' => '[]'];
        $this->db->table('users')->where('id', $agent)->update($on);

        $this->withSession($this->sessionFor($agent))->get('account/security')->assertOK();
        $this->postForm('account/security/disable', ['password' => 'password'], $this->sessionFor($agent))->assertRedirectTo('/account/security');
        $this->assertNull($this->db->table('users')->where('id', $agent)->get()->getRow()->totp_enabled_at, 'local account: the password confirms');

        // An SSO account has no password anyone knows: a current code confirms.
        $requester = (int) $this->userByEmail(self::REQUESTER_EMAIL)['id'];
        $this->db->table('users')->where('id', $requester)->update($on + ['auth_provider' => 'oidc']);
        $this->postForm('account/security/disable', ['code' => Totp::code($secret)], $this->sessionFor($requester))->assertRedirectTo('/account/security');
        $this->assertNull($this->db->table('users')->where('id', $requester)->get()->getRow()->totp_enabled_at, 'SSO account: the code confirms');
    }

    public function testEnablingTwoFactorEndsOtherSessions(): void
    {
        $agent   = $this->userByEmail(self::AGENT_EMAIL);
        $id      = (int) $agent['id'];
        $before  = $this->epoch($id);
        $secret  = Totp::generateSecret();
        $session = $this->sessionFor($id) + ['totp_pending_secret' => $secret];

        // Turning it on takes the password as well as a code from the new app.
        $this->postForm('account/security/enable', ['code' => Totp::code($secret)], $session);
        $this->assertNull($this->db->table('users')->where('id', $id)->get()->getRow()->totp_enabled_at, 'not without the password');

        $result = $this->postForm('account/security/enable', ['code' => Totp::code($secret), 'password' => 'password'], $session);

        $result->assertRedirectTo('/account/security');
        $this->assertNotNull($this->db->table('users')->where('id', $id)->get()->getRow()->totp_enabled_at, '2FA was not enabled');
        $this->assertSame($before + 1, $this->epoch($id), 'other sessions must be signed out');
        // ...while the session that turned it on carries the new epoch and stays in.
        $result->assertSessionHas('session_epoch', $before + 1);
    }

    public function testAdminTwoFactorResetSignsTheUserOutEverywhere(): void
    {
        $admin = $this->userByEmail(self::ADMIN_EMAIL);
        $id    = (int) $this->userByEmail(self::AGENT_EMAIL)['id'];
        $this->db->table('users')->where('id', $id)->update(['totp_secret' => 'x', 'totp_enabled_at' => date('Y-m-d H:i:s')]);
        $this->giveRememberToken($id);
        $before = $this->epoch($id);

        $this->postForm('app/admin/identity/users/' . $id . '/reset-2fa', [], $this->sessionFor((int) $admin['id']))->assertRedirect();

        $this->assertSame($before + 1, $this->epoch($id));
        $this->assertNull($this->rememberSelector($id));
    }

    public function testDeactivationEndsSessionsForGood(): void
    {
        $admin = $this->userByEmail(self::ADMIN_EMAIL);
        $id    = (int) $this->userByEmail(self::AGENT_EMAIL)['id'];
        $this->giveRememberToken($id);
        $old    = $this->sessionFor($id);
        $before = $this->epoch($id);

        $this->postForm('app/admin/toggle/agent/' . $id, [], $this->sessionFor((int) $admin['id']))->assertRedirect();
        $this->assertSame($before + 1, $this->epoch($id));
        $this->assertNull($this->rememberSelector($id));

        // Reactivated later, the old session must not come back to life.
        $this->db->table('users')->where('id', $id)->update(['active' => 1]);
        $this->withSession($old)->get('app/dashboard')->assertRedirectTo('/login?signed_out=1');
    }

    public function testTokenCannotActAsAnotherAdministrator(): void
    {
        $admin = $this->userByEmail(self::ADMIN_EMAIL);
        $now   = date('Y-m-d H:i:s');
        $this->db->table('users')->insert([
            'name'       => 'Second Admin', 'email' => 'second.admin@tickethub.co', 'password_hash' => 'x',
            'role'       => 'Administrator', 'title' => 'Admin', 'color' => 'brand', 'active' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $other   = (int) $this->db->insertID();
        $session = $this->sessionFor((int) $admin['id']);

        $this->postForm('app/admin/tokens', ['name' => 'as other admin', 'user_id' => $other], $session);
        $this->assertSame(0, $this->db->table('api_tokens')->where('user_id', $other)->countAllResults());

        $this->postForm('app/admin/tokens', ['name' => 'as me', 'user_id' => (int) $admin['id']], $session);
        $this->assertSame(1, $this->db->table('api_tokens')->where('user_id', (int) $admin['id'])->countAllResults());

        $agent = (int) $this->userByEmail(self::AGENT_EMAIL)['id'];
        $this->postForm('app/admin/tokens', ['name' => 'as agent', 'user_id' => $agent], $session);
        $this->assertSame(1, $this->db->table('api_tokens')->where('user_id', $agent)->countAllResults());
    }

    public function testRequesterTokenSeesOnlyWhatThePortalShows(): void
    {
        $requester = $this->userByEmail(self::REQUESTER_EMAIL);
        $ticket    = $this->db->table('tickets')->where('requester_id', $requester['id'])->get()->getRowArray();
        $this->assertNotNull($ticket, 'seed has no ticket for the requester');
        $now = date('Y-m-d H:i:s');

        foreach (['Assigned to Devin Park by routing rule "VPN"', 'Status changed to Open'] as $body) {
            $this->db->table('ticket_messages')->insert([
                'ticket_id' => $ticket['id'], 'kind' => 'system', 'user_id' => null, 'body' => $body, 'attachments' => '[]', 'created_at' => $now,
            ]);
        }
        $token = bin2hex(random_bytes(24));
        $this->db->table('api_tokens')->insert([
            'user_id' => (int) $requester['id'], 'name' => 'requester', 'token_hash' => hash('sha256', $token), 'created_at' => $now,
        ]);

        $result = $this->withHeaders(['Authorization' => 'Bearer ' . $token])->get('api/tickets/' . $ticket['code']);

        $result->assertStatus(200);
        $bodies = array_column(json_decode($result->response()->getBody(), true)['messages'], 'body');
        $this->assertContains('Status changed to Open', $bodies);
        $this->assertNotContains('Assigned to Devin Park by routing rule "VPN"', $bodies);
    }
}
