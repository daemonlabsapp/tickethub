<?php

declare(strict_types=1);

namespace App\Libraries\Http;

use CodeIgniter\HTTP\CURLRequest;

/**
 * An HTTP client for addresses an administrator configures (the OIDC issuer
 * and the endpoints its discovery document names, the PDQ Connect API).
 *
 * Every request checks its URL with th_outbound_resolve() and then connects
 * to exactly the address that check approved (CURLOPT_RESOLVE), so a DNS
 * answer that changes between the check and the connection (DNS rebinding)
 * cannot send the request, or the credentials it carries, inside the
 * network. The host name is kept for TLS, so certificate and host name
 * checks still apply. Redirects are never followed: a redirect is returned
 * as it is, and nothing is sent to a destination that was not checked.
 *
 * Reach it as service('outboundcurl'); tests swap it like curlrequest.
 */
class PinnedCurlRequest extends CURLRequest
{
    /**
     * The approved target of the request being sent.
     *
     * @var array{host: string, port: int, ip: string}|null
     */
    private ?array $pin = null;

    public function send(string $method, string $url)
    {
        helper('tickethub');
        $error  = null;
        $target = th_outbound_resolve($url, $error);
        if ($target === null) {
            throw OutboundRefused::because($error ?? 'that address is not allowed.');
        }
        $this->pin = $target;

        try {
            return parent::send($method, $url);
        } finally {
            $this->pin = null;
        }
    }

    protected function setCURLOptions(array $curlOptions = [], array $config = [])
    {
        $curlOptions = parent::setCURLOptions($curlOptions, $config);

        return self::pinOptions($curlOptions, $this->pin);
    }

    /**
     * The cURL options that hold a request to its approved address.
     *
     * @param array<int, mixed>                               $curlOptions
     * @param array{host: string, port: int, ip: string}|null $pin
     *
     * @return array<int, mixed>
     */
    public static function pinOptions(array $curlOptions, ?array $pin): array
    {
        if ($pin === null) {
            throw OutboundRefused::because('the address was not checked.');
        }
        $ip = str_contains($pin['ip'], ':') ? '[' . $pin['ip'] . ']' : $pin['ip'];

        $curlOptions[CURLOPT_RESOLVE]        = [$pin['host'] . ':' . $pin['port'] . ':' . $ip];
        $curlOptions[CURLOPT_FOLLOWLOCATION] = false;
        $curlOptions[CURLOPT_PROTOCOLS]      = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        unset($curlOptions[CURLOPT_MAXREDIRS], $curlOptions[CURLOPT_REDIR_PROTOCOLS]);

        return $curlOptions;
    }
}
