<?php

declare(strict_types=1);

namespace App\Libraries;

use Closure;
use Config\Services;
use Throwable;

/**
 * App-only (client-credentials) access token for Microsoft Graph, from the
 * Entra app registration configured under Admin → Single sign-on
 * (azure_tenant_id / azure_client_id / azure_client_secret).
 *
 * Shared by GraphMail (reading the service mailbox) and Mailer (sending with
 * the Graph transport). A token is cached for the rest of the request (or CLI
 * run) until shortly before it expires, so a notification fan-out does not ask
 * Entra for a token per recipient. The cache is keyed on the credentials, so
 * changing them mid-process never reuses a token minted for the old ones.
 */
class GraphToken
{
    public const SCOPE = 'https://graph.microsoft.com/.default';

    /**
     * Test seam: fn (string $tenant, string $clientId, string $secret): array{status:int, body:string}
     * replaces the HTTP call to the Entra token endpoint.
     */
    public static ?Closure $fetcher = null;

    /**
     * @var array<string, array{token: string, expires: int}>
     */
    private static array $cache = [];

    private static ?string $lastError = null;

    public static function credentialsPresent(): bool
    {
        return Settings::get('azure_tenant_id') !== ''
            && Settings::get('azure_client_id') !== ''
            && Settings::get('azure_client_secret') !== '';
    }

    /**
     * A bearer token, or null (see lastError()) when Entra refused or could not be reached.
     */
    public static function get(): ?string
    {
        self::$lastError = null;
        if (! self::credentialsPresent()) {
            self::$lastError = 'The Entra app registration (tenant, client id, secret) is not set under Admin → Single sign-on.';

            return null;
        }
        $tenant = Settings::get('azure_tenant_id');
        $client = Settings::get('azure_client_id');
        $secret = Settings::get('azure_client_secret');
        $key    = hash('sha256', $tenant . "\0" . $client . "\0" . $secret);

        if (isset(self::$cache[$key]) && self::$cache[$key]['expires'] > time()) {
            return self::$cache[$key]['token'];
        }

        try {
            $res = self::$fetcher !== null
                ? (self::$fetcher)($tenant, $client, $secret)
                : self::request($tenant, $client, $secret);
        } catch (Throwable $e) {
            // Deliberately broad: callers get null plus lastError(), never an exception mid-send or mid-poll.
            self::$lastError = 'Could not reach Microsoft Entra: ' . $e->getMessage();
            log_message('error', 'GraphToken: token request failed: {msg}', ['msg' => $e->getMessage()]);

            return null;
        }

        $json = json_decode((string) ($res['body'] ?? ''), true);
        $json = is_array($json) ? $json : [];
        if (empty($json['access_token']) || ! is_string($json['access_token'])) {
            // Entra's error body carries a code and a description (plus trace ids),
            // never the secret; log only the two fields an admin can act on.
            $code            = is_string($json['error'] ?? null) ? $json['error'] : ('HTTP ' . (int) ($res['status'] ?? 0));
            $desc            = is_string($json['error_description'] ?? null) ? strtok($json['error_description'], "\r\n") : '';
            self::$lastError = trim($code . ($desc !== '' ? ': ' . $desc : ''));
            log_message('error', 'GraphToken: no token from Entra — {err}', ['err' => self::$lastError]);

            return null;
        }

        // Refresh a minute early so a token never expires mid-call.
        $ttl               = max(60, (int) ($json['expires_in'] ?? 3600)) - 60;
        self::$cache[$key] = ['token' => $json['access_token'], 'expires' => time() + $ttl];

        return $json['access_token'];
    }

    /**
     * Why the last get() returned null; null after a success.
     */
    public static function lastError(): ?string
    {
        return self::$lastError;
    }

    /**
     * Drop cached tokens (tests, or after the credentials change in a long-lived process).
     */
    public static function flush(): void
    {
        self::$cache     = [];
        self::$lastError = null;
    }

    /**
     * @return array{status:int, body:string}
     */
    private static function request(string $tenant, string $clientId, string $secret): array
    {
        $http = Services::curlrequest(['timeout' => 15, 'http_errors' => false], null, null, false);
        $res  = $http->post(
            'https://login.microsoftonline.com/' . rawurlencode($tenant) . '/oauth2/v2.0/token',
            ['form_params' => [
                'client_id'     => $clientId,
                'client_secret' => $secret,
                'grant_type'    => 'client_credentials',
                'scope'         => self::SCOPE,
            ]],
        );

        return ['status' => $res->getStatusCode(), 'body' => (string) $res->getBody()];
    }
}
