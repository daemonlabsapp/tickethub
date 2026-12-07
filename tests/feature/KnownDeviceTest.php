<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AccountController;
use App\Libraries\KnownDevice;
use App\Libraries\PasswordFailures;
use Tests\Support\FeatureTestCase;

/**
 * A browser that has signed in to an account before keeps its own failure
 * count (KnownDevice), so someone who pauses the account from elsewhere does
 * not lock its owner out of it.
 *
 * @internal
 */
final class KnownDeviceTest extends FeatureTestCase
{
    private const ADMIN_EMAIL   = 'maya.ortiz@tickethub.co';
    private const AGENT_EMAIL   = 'devin.park@tickethub.co';
    private const DEMO_PASSWORD = 'password';

    protected function tearDown(): void
    {
        service('superglobals')->unsetCookie(KnownDevice::COOKIE);
        parent::tearDown();
    }

    /**
     * Sign in once and send the device cookie it returns with the requests that follow.
     */
    private function signInOnce(string $email): string
    {
        $result = $this->postForm('login', ['email' => $email, 'password' => self::DEMO_PASSWORD]);
        $result->assertSessionHas('user_id');
        $cookie = $result->response()->getCookie(KnownDevice::COOKIE);
        $this->assertNotNull($cookie, 'a completed sign-in must remember the browser');
        $this->assertTrue($cookie->isHTTPOnly());
        service('superglobals')->setCookie(KnownDevice::COOKIE, $cookie->getValue());

        return $cookie->getValue();
    }

    private function pauseAccount(object $cache, string $email): void
    {
        $cache->save(PasswordFailures::key($email), PasswordFailures::LIMIT, PasswordFailures::LOCK_SECONDS);
    }

    public function testTheOwnersBrowserStillSignsInWhileTheAccountIsPaused(): void
    {
        $cache = cache();
        $this->signInOnce(self::AGENT_EMAIL);
        $this->pauseAccount($cache, self::AGENT_EMAIL);

        $result = $this->postForm('login', ['email' => self::AGENT_EMAIL, 'password' => self::DEMO_PASSWORD]);

        $result->assertRedirectTo('/app/dashboard');
        $result->assertSessionHas('user_id', (int) $this->userByEmail(self::AGENT_EMAIL)['id']);
        // The owner's success does not hand whoever paused it a fresh allowance.
        $this->assertSame(PasswordFailures::LIMIT, (int) $cache->get(PasswordFailures::key(self::AGENT_EMAIL)));
    }

    public function testAnUnknownBrowserIsStillPaused(): void
    {
        $cache = cache();
        $this->pauseAccount($cache, self::AGENT_EMAIL);
        service('superglobals')->setCookie(KnownDevice::COOKIE, str_repeat('ab', 16)); // made up

        $result = $this->postForm('login', ['email' => self::AGENT_EMAIL, 'password' => self::DEMO_PASSWORD]);

        $result->assertRedirectTo('/login');
        $result->assertSessionMissing('user_id');
        $this->assertSame(1, $this->db->table('audit_log')->where('action', 'login.account_paused')->countAllResults());
    }

    public function testABrowserKnownForAnotherAccountIsStillPaused(): void
    {
        $cache = cache();
        $this->signInOnce(self::ADMIN_EMAIL);
        $this->pauseAccount($cache, self::AGENT_EMAIL);

        $result = $this->postForm('login', ['email' => self::AGENT_EMAIL, 'password' => self::DEMO_PASSWORD]);

        $result->assertRedirectTo('/login');
        $result->assertSessionMissing('user_id');
    }

    public function testAKnownBrowsersFailuresCountOnTheirOwn(): void
    {
        $cache  = cache();
        $device = $this->signInOnce(self::AGENT_EMAIL);

        $this->postForm('login', ['email' => self::AGENT_EMAIL, 'password' => 'wrong'])->assertRedirectTo('/login');

        $this->assertSame(1, (int) $cache->get(PasswordFailures::deviceKey($device)));
        $this->assertNull($cache->get(PasswordFailures::key(self::AGENT_EMAIL)));
    }

    public function testAKnownBrowserIsPausedAtItsOwnCap(): void
    {
        $cache  = cache();
        $device = $this->signInOnce(self::AGENT_EMAIL);
        $cache->save(PasswordFailures::deviceKey($device), PasswordFailures::LIMIT, PasswordFailures::LOCK_SECONDS);

        $result = $this->postForm('login', ['email' => self::AGENT_EMAIL, 'password' => self::DEMO_PASSWORD]);

        $result->assertRedirectTo('/login');
        $result->assertSessionMissing('user_id');
        $this->assertSame(1, $this->db->table('audit_log')->where('action', 'login.device_paused')->countAllResults());
    }

    public function testThePasswordCanBeChangedFromAKnownBrowserWhileTheAccountIsPaused(): void
    {
        $cache = cache();
        $agent = $this->userByEmail(self::AGENT_EMAIL);
        $this->signInOnce(self::AGENT_EMAIL);
        $this->pauseAccount($cache, self::AGENT_EMAIL);

        $result = $this->postForm('account/password', [
            'current' => self::DEMO_PASSWORD, 'password' => 'Tidal-Lantern-Orchid-84', 'confirm' => 'Tidal-Lantern-Orchid-84',
        ], $this->sessionFor((int) $agent['id']));

        $result->assertRedirect();
        $this->assertNotSame(['msg' => AccountController::passwordPausedMessage(), 'kind' => 'warn'], session('toast'));
        $hash = (string) $this->db->table('users')->select('password_hash')->where('id', $agent['id'])->get()->getRow()->password_hash;
        $this->assertTrue(password_verify('Tidal-Lantern-Orchid-84', $hash));
    }
}
