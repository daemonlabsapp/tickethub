<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Session\Handlers\ArrayHandler;
use CodeIgniter\Session\Session;
use Config\Services;
use Config\Session as SessionConfig;

/**
 * A session that lives only in memory for the current request: no PHP
 * session is started, nothing is written to the session store and no
 * cookie is ever sent.
 *
 * API requests use it (see App\Filters\ApiAuth). The controllers read the
 * caller from session() exactly as for a browser, so scoping and audit work
 * unchanged — but there is no stored session that could outlive the request.
 * The previous approach used the real session and tore it down in an after
 * filter; when a controller threw, the after filter never ran and the 500
 * response carried a cookie for a fully signed-in session (no 2FA asked).
 */
final class StatelessSession extends Session
{
    /**
     * Replaces the shared session service with a fresh in-memory one.
     */
    public static function install(): self
    {
        $config  = config(SessionConfig::class);
        $session = new self(new ArrayHandler($config, '0.0.0.0'), $config);
        $session->setLogger(service('logger'));
        $session->start();
        Services::injectMock('session', $session);

        return $session;
    }

    protected function configure()
    {
        // Leave PHP's session ini settings alone: nothing here uses them.
        // start() still validates any incoming cookie against this pattern.
        $this->sidRegexp = '[0-9a-f]{32}';
    }

    protected function setSaveHandler()
    {
    }

    protected function startSession()
    {
        $_SESSION = [];
    }

    protected function setCookie()
    {
    }

    public function regenerate(bool $destroy = false)
    {
    }

    public function destroy()
    {
        $_SESSION = [];
    }

    public function close()
    {
    }
}
