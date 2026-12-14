<?php

declare(strict_types=1);

namespace App\Filters;

use App\Libraries\Audit;
use App\Libraries\StatelessSession;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Bearer-token auth for the JSON API.
 *
 * A token maps to a user, so an API call carries that person's role and group
 * scope rather than being an anonymous superuser. The token is only ever stored
 * hashed; the lookup is by hash, so a leaked database yields nothing usable.
 *
 * The caller is carried in session() so the controllers work unchanged, but
 * on API routes that session is App\Libraries\StatelessSession: in memory
 * only, never stored, never sent as a cookie. So an API token can never turn
 * into a browser login — not even when a controller throws and after filters
 * are skipped, which is how the previous store-then-destroy approach leaked a
 * fully signed-in session cookie on 500 responses.
 */
class ApiAuth implements FilterInterface
{
    /**
     * Requests per minute, per token.
     */
    private const RATE_LIMIT = 120;

    public function before(RequestInterface $request, $arguments = null)
    {
        // First, before anything can touch session(): API requests get a
        // request-only session with no storage and no cookie.
        StatelessSession::install();

        $header = (string) $request->getHeaderLine('Authorization');
        if (! preg_match('/^Bearer\s+(\S+)$/i', $header, $m)) {
            return $this->deny('Missing bearer token', 401);
        }

        $db  = db_connect();
        $row = $db->table('api_tokens')
            ->where('token_hash', hash('sha256', $m[1]))
            ->where('revoked_at', null)
            ->get()->getRowArray();

        if (! $row) {
            return $this->deny('Invalid or revoked token', 401);
        }
        if (! empty($row['expires_at']) && strtotime($row['expires_at']) < time()) {
            return $this->deny('Token has expired', 401);
        }

        $user = $db->table('users')->where('id', $row['user_id'])->where('active', 1)->get()->getRowArray();
        if (! $user) {
            return $this->deny('The account behind this token is inactive', 403);
        }
        // A token carries the powers of the role it was made for. Once its
        // person's role changes (a demotion, or a promotion that should get a
        // fresh token) it is revoked rather than quietly following the change.
        if (! empty($row['issued_role']) && $row['issued_role'] !== $user['role']) {
            $db->table('api_tokens')->where('id', $row['id'])->update(['revoked_at' => date('Y-m-d H:i:s')]);
            Audit::log('api.token_revoked_role_change', $row['name'] . ' (' . $row['issued_role'] . ' → ' . $user['role'] . ')', (int) $user['id']);

            return $this->deny('Invalid or revoked token', 401);
        }

        // Token bucket per token id: 120/min, refilling continuously.
        $throttler = service('throttler');
        if ($throttler->check('api_token_' . $row['id'], self::RATE_LIMIT, MINUTE) === false) {
            return $this->deny('Rate limit exceeded: ' . self::RATE_LIMIT . ' requests per minute per token', 429)
                ->setHeader('Retry-After', (string) max(1, (int) ceil($throttler->getTokenTime())));
        }

        // Touch last-used so stale tokens are identifiable in the admin list.
        $db->table('api_tokens')->where('id', $row['id'])->update(['last_used_at' => date('Y-m-d H:i:s')]);

        // Downstream controllers read the session the same way a browser request
        // would, so scoping and audit attribution need no special-casing.
        session()->set([
            'user_id'   => (int) $user['id'],
            'role'      => $user['role'],
            'api_token' => (int) $row['id'],
        ]);

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        // Belt and braces: nothing should have queued a session cookie, but if
        // anything did, it must not leave on an API response.
        $this->stripSessionCookie($response);

        return null;
    }

    /**
     * PHP queues the session Set-Cookie itself at session_start(), and the
     * framework may queue another via its cookie store on regenerate. Remove both.
     */
    private function stripSessionCookie(ResponseInterface $response): void
    {
        $name = config('Session')->cookieName;

        if (! headers_sent()) {
            header_remove('Set-Cookie');
        }
        if ($response->hasCookie($name)) {
            // The store is immutable and the property has no setter; rebind a
            // closure so the response drops just that cookie.
            (function () use ($name): void {
                /** @var Response $this */
                $this->cookieStore = $this->cookieStore->remove($name);
            })->call($response);
        }
    }

    private function deny(string $message, int $code): ResponseInterface
    {
        $response = service('response')
            ->setStatusCode($code)
            ->setJSON(['error' => $message]);
        $this->stripSessionCookie($response);

        return $response;
    }
}
