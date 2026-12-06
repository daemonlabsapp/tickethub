<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * What the login page says when an identity provider redirects back with
 * `?error=…&error_description=…`. Those parameters are whatever is in the
 * link, so anyone could craft a TicketHub login URL showing their own wording
 * (a phishing aid even when escaped). The page therefore only ever shows a
 * fixed sentence chosen from the error code; the raw values go to the log.
 */
final class SsoErrors
{
    /**
     * Well-known OAuth 2.0 / OpenID Connect / Entra error codes => fixed sentence.
     */
    private const KNOWN = [
        'access_denied'              => 'was cancelled, or your account is not allowed to use TicketHub. Try again, or contact your administrator.',
        'consent_required'           => 'needs an administrator to approve TicketHub for your organisation first. Contact your administrator.',
        'login_required'             => 'needs you to sign in to your account again. Try again.',
        'interaction_required'       => 'needs you to sign in to your account again. Try again.',
        'account_selection_required' => 'needs you to choose an account. Try again.',
        'temporarily_unavailable'    => 'is temporarily unavailable. Try again in a few minutes.',
        'server_error'               => 'is temporarily unavailable. Try again in a few minutes.',
        'invalid_request'            => 'is not set up correctly for TicketHub. Contact your administrator.',
        'invalid_client'             => 'is not set up correctly for TicketHub. Contact your administrator.',
        'unauthorized_client'        => 'is not set up correctly for TicketHub. Contact your administrator.',
        'invalid_scope'              => 'is not set up correctly for TicketHub. Contact your administrator.',
        'unsupported_response_type'  => 'is not set up correctly for TicketHub. Contact your administrator.',
    ];

    /**
     * The message for the login page. $what is a fixed noun phrase from the
     * caller's code ("Microsoft sign-in", "Single sign-on"), never request data.
     */
    public static function message(string $what, string $code): string
    {
        $code = strtolower(trim($code));

        return $what . ' ' . (self::KNOWN[$code] ?? 'was cancelled or failed. Try again, or contact your administrator.');
    }

    /**
     * Make an untrusted string safe to put in one log line: valid UTF-8,
     * control and invisible formatting characters (newlines, ANSI escapes,
     * bidi overrides) replaced by spaces, and at most $max characters.
     */
    public static function forLog(string $value, int $max = 200): string
    {
        $value = mb_scrub($value, 'UTF-8');
        $value = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $value));
        if (mb_strlen($value, 'UTF-8') > $max) {
            $value = mb_substr($value, 0, $max, 'UTF-8') . '…';
        }

        return $value;
    }
}
