<?php

declare(strict_types=1);

namespace App\Filters;

use App\Libraries\Csp;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Content-Security-Policy and HSTS on every response.
 *
 * Scripts: only files from this site and inline blocks carrying this
 * request's nonce (App\Libraries\Csp) run — no 'unsafe-inline', no CDN. An
 * injected <script> or onerror= handler therefore does nothing even if
 * escaping ever misses one. Styles keep 'unsafe-inline' (inline style
 * attributes are used throughout and style injection cannot run code).
 * Also: no plugins, <base> pinned, forms post only here, no framing elsewhere.
 * Output escaping and the HTML sanitizer remain the first line of defence.
 * Pages with other needs (the API docs) send their own policy, which wins.
 *
 * HSTS: CodeIgniter's force_https() only sends Strict-Transport-Security on
 * the http→https redirect, which browsers ignore (HSTS over plain HTTP is
 * discarded), so production never actually got it. Sent here on HTTPS
 * responses in production.
 */
class SecurityHeaders implements FilterInterface
{
    public static function policy(): string
    {
        // Development only: CodeIgniter's debug toolbar injects its own inline
        // scripts without a nonce. Production (no toolbar) gets the strict policy.
        $scripts = ENVIRONMENT === 'development'
            ? "script-src 'self' 'unsafe-inline'; "
            : "script-src 'self' 'nonce-" . Csp::nonce() . "'; script-src-attr 'none'; ";

        return "default-src 'self'; "
            . $scripts
            . "style-src 'self' 'unsafe-inline'; "
            . "font-src 'self' data:; "
            // Only this site's images: the sanitizer and Markdown renderer keep
            // no remote ones, and the policy enforces the same if one slips by.
            . "img-src 'self' data: blob:; "
            . "connect-src 'self'; "
            . "object-src 'none'; "
            . "base-uri 'self'; "
            . "form-action 'self'; "
            . "frame-ancestors 'self'";
    }

    /**
     * A new request gets a new nonce (see Config\Filters).
     *
     * @param mixed|null $arguments
     */
    public function before(RequestInterface $request, $arguments = null)
    {
        Csp::reset();

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        if (! $response->hasHeader('Content-Security-Policy')) {
            $response->setHeader('Content-Security-Policy', self::policy());
        }
        if (ENVIRONMENT === 'production' && $request instanceof IncomingRequest && $request->isSecure()) {
            $response->setHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        $response->setHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');

        return $response;
    }
}
