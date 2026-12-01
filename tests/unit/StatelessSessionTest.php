<?php

use App\Filters\SessionUser;
use App\Libraries\StatelessSession;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;

/**
 * API requests must never produce a stored or cookie-backed session: an API
 * token once turned into a full browser login (no 2FA) when a controller threw
 * and the old "destroy the session in after()" step was skipped.
 *
 * @internal
 */
final class StatelessSessionTest extends CIUnitTestCase
{
    protected function tearDown(): void
    {
        Services::reset(true);
        $_SESSION = [];
        parent::tearDown();
    }

    public function testInstallReplacesTheSessionServiceWithAMemoryOnlyOne(): void
    {
        $session = StatelessSession::install();

        $this->assertSame($session, session());
        $session->set(['user_id' => 1, 'role' => 'Administrator', 'api_token' => 7]);
        $this->assertSame(1, session()->get('user_id'));
        $this->assertNotSame(PHP_SESSION_ACTIVE, session_status(), 'no PHP session may be started');
        $this->assertSame('', session_id(), 'no session id, so nothing to put in a cookie');
    }

    public function testDestroyClearsTheRequestData(): void
    {
        $session = StatelessSession::install();
        $session->set('user_id', 1);
        $session->destroy();

        $this->assertNull($session->get('user_id'));
    }

    public function testAStoredSessionCarryingAnApiTokenIsTreatedAsLeaked(): void
    {
        $api = StatelessSession::install();
        $api->set('api_token', 7);
        $this->assertFalse(SessionUser::isLeakedApiSession($api), 'the API request itself is fine');

        $browser = Services::session(null, false);
        $browser->set(['user_id' => 1, 'api_token' => 7]);
        $this->assertTrue(SessionUser::isLeakedApiSession($browser));

        $browser->remove('api_token');
        $this->assertFalse(SessionUser::isLeakedApiSession($browser));
    }
}
