<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AccountController;
use App\Libraries\PasswordFailures;
use Tests\Support\FeatureTestCase;

/**
 * The "current password" boxes (change password, turn off 2FA) share the
 * per-account failure cap that sign-in uses, so a stolen session cannot
 * guess the password without limit.
 *
 * @internal
 */
final class PasswordCheckThrottleTest extends FeatureTestCase
{
    private const AGENT_EMAIL   = 'devin.park@tickethub.co';
    private const DEMO_PASSWORD = 'password';

    private function hash(int $id): string
    {
        return (string) $this->db->table('users')->select('password_hash')->where('id', $id)->get()->getRow()->password_hash;
    }

    public function testKeyIsTheLoginCounter(): void
    {
        $this->assertSame('loginfail_' . md5(self::AGENT_EMAIL), PasswordFailures::key(' Devin.Park@TicketHub.co '));
    }

    public function testWrongCurrentPasswordIsCounted(): void
    {
        $agent = $this->userByEmail(self::AGENT_EMAIL);
        $cache = cache();

        $this->postForm('account/password', ['current' => 'wrong', 'password' => 'A-new-passw0rd!', 'confirm' => 'A-new-passw0rd!'], $this->sessionFor((int) $agent['id']))
            ->assertRedirect();

        $this->assertSame(1, (int) $cache->get(PasswordFailures::key(self::AGENT_EMAIL)));
    }

    public function testPasswordChangePausedOnceTheCapIsReached(): void
    {
        $agent  = $this->userByEmail(self::AGENT_EMAIL);
        $before = $this->hash((int) $agent['id']);
        cache()->save(PasswordFailures::key(self::AGENT_EMAIL), PasswordFailures::LIMIT, PasswordFailures::LOCK_SECONDS);

        // Even the right current password is refused while paused.
        $result = $this->postForm('account/password', [
            'current' => self::DEMO_PASSWORD, 'password' => 'A-new-passw0rd!', 'confirm' => 'A-new-passw0rd!',
        ], $this->sessionFor((int) $agent['id']));

        $result->assertRedirect();
        $result->assertSessionHas('toast', ['msg' => AccountController::passwordPausedMessage(), 'kind' => 'warn']);
        $this->assertSame($before, $this->hash((int) $agent['id']), 'password must not change while paused');
        $this->assertSame(1, $this->db->table('audit_log')->where('action', 'password.change_paused')->countAllResults());
    }

    public function testTwoFactorDisablePausedOnceTheCapIsReached(): void
    {
        $agent = $this->userByEmail(self::AGENT_EMAIL);
        $id    = (int) $agent['id'];
        $this->db->table('users')->where('id', $id)->update(['totp_secret' => 'x', 'totp_enabled_at' => date('Y-m-d H:i:s')]);
        cache()->save(PasswordFailures::key(self::AGENT_EMAIL), PasswordFailures::LIMIT, PasswordFailures::LOCK_SECONDS);

        $this->postForm('account/security/disable', ['password' => self::DEMO_PASSWORD], $this->sessionFor($id))
            ->assertRedirectTo('/account/security');

        $this->assertNotNull($this->db->table('users')->where('id', $id)->get()->getRow()->totp_enabled_at, '2FA must stay on while paused');
    }
}
