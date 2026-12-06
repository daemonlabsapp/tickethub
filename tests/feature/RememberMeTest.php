<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\RememberMe;
use App\Libraries\Settings;
use CodeIgniter\Test\TestResponse;
use Tests\Support\FeatureTestCase;

/**
 * "Remember me on this device" (App\Libraries\RememberMe): signing in from
 * the th_remember cookie, rotating it, and every way it is refused.
 *
 * @internal
 */
final class RememberMeTest extends FeatureTestCase
{
    private const MAYA   = 1;   // Administrator
    private const JORDAN = 7; // Requester

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearMustChangePassword();
    }

    protected function tearDown(): void
    {
        service('superglobals')->unsetCookie(RememberMe::COOKIE);
        parent::tearDown();
    }

    /**
     * Give the account a remembered device and return the cookie value.
     */
    private function remember(int $userId, int $expiresIn = 86400): string
    {
        $this->db->table('users')->where('id', $userId)->update([
            'remember_selector'  => 'sel' . $userId,
            'remember_validator' => hash('sha256', 'validator' . $userId),
            'remember_expires'   => date('Y-m-d H:i:s', time() + $expiresIn),
        ]);

        return 'sel' . $userId . ':validator' . $userId;
    }

    private function getWithCookie(string $path, string $cookie): TestResponse
    {
        service('superglobals')->setCookie(RememberMe::COOKIE, $cookie);

        return $this->withSession([])->get($path);
    }

    private function token(int $userId): array
    {
        return $this->db->table('users')->select('remember_selector, remember_validator, remember_expires')
            ->where('id', $userId)->get()->getRowArray();
    }

    public function testAValidCookieSignsInAndRotatesTheToken(): void
    {
        $result = $this->getWithCookie('login', $this->remember(self::MAYA));

        $result->assertRedirectTo('/app/dashboard');
        $result->assertSessionHas('user_id', self::MAYA);
        $result->assertSessionHas('role', 'Administrator');

        // A fresh selector and validator, and the new cookie goes out on the redirect.
        $token = $this->token(self::MAYA);
        $this->assertNotSame('sel' . self::MAYA, $token['remember_selector']);
        $cookie = $result->response()->getCookie(RememberMe::COOKIE);
        $this->assertNotNull($cookie, 'the rotated cookie must reach the browser');
        [$selector, $validator] = explode(':', $cookie->getValue(), 2);
        $this->assertSame($token['remember_selector'], $selector);
        $this->assertSame($token['remember_validator'], hash('sha256', $validator));
        $this->assertTrue($cookie->isHTTPOnly());
        $this->assertSame(config('Cookie')->samesite, $cookie->getSameSite());
    }

    public function testARequesterLandsOnThePortal(): void
    {
        $this->getWithCookie('login', $this->remember(self::JORDAN))->assertRedirectTo('/portal');
    }

    public function testTheSiteRootAlsoCarriesTheRotatedCookie(): void
    {
        $result = $this->getWithCookie('/', $this->remember(self::JORDAN));

        $result->assertRedirectTo('/portal');
        $this->assertNotNull($result->response()->getCookie(RememberMe::COOKIE));
    }

    public function testAWrongValidatorIsIgnored(): void
    {
        $this->remember(self::MAYA);

        $result = $this->getWithCookie('login', 'sel' . self::MAYA . ':not-the-validator');

        $result->assertOK();
        $result->assertSessionMissing('user_id');
        $this->assertSame('sel' . self::MAYA, $this->token(self::MAYA)['remember_selector'], 'a guess must not burn the real token');
    }

    public function testAMalformedCookieIsIgnored(): void
    {
        $this->remember(self::MAYA);

        $this->getWithCookie('login', 'garbage')->assertSessionMissing('user_id');
        $this->getWithCookie('login', 'a:b:c')->assertSessionMissing('user_id');
    }

    public function testAnExpiredTokenIsForgotten(): void
    {
        $cookie = $this->remember(self::MAYA, -60);

        $result = $this->getWithCookie('login', $cookie);

        $result->assertSessionMissing('user_id');
        $this->assertNull($this->token(self::MAYA)['remember_selector']);
    }

    public function testADeactivatedAccountIsNotSignedIn(): void
    {
        $cookie = $this->remember(self::JORDAN);
        $this->db->table('users')->where('id', self::JORDAN)->update(['active' => 0]);

        $this->getWithCookie('login', $cookie)->assertSessionMissing('user_id');
    }

    public function testRequiringSingleSignOnRetiresLocalPasswordCookies(): void
    {
        Settings::saveMany(['sso_required_roles' => 'all']);
        $cookie = $this->remember(self::JORDAN);

        $this->getWithCookie('login', $cookie)->assertSessionMissing('user_id');
        $this->assertNull($this->token(self::JORDAN)['remember_selector']);
    }

    public function testLoggingOutForgetsTheDevice(): void
    {
        $this->remember(self::MAYA);

        $result = $this->postForm('logout', [], $this->sessionFor(self::MAYA));

        $result->assertRedirectTo('/login');
        $this->assertNull($this->token(self::MAYA)['remember_selector']);
    }
}
