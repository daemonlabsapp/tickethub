<?php

declare(strict_types=1);

namespace Tests\Support;

use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;
use CodeIgniter\Test\Mock\MockCURLRequest;
use Config\App;
use Config\Services;
use LogicException;

/**
 * Stand-in for the `curlrequest` service: answers each request with the next
 * queued response and records what was sent, so a test can play an identity
 * provider's token endpoint (or any other HTTP peer) without the network.
 *
 *   $http = QueuedCurlRequest::install();
 *   $http->queue(200, ['id_token' => '...']);
 *   ... exercise the code ...
 *   $http->sent[0]['url'];  // what was called
 *
 * A request with nothing queued fails loudly instead of returning an empty
 * 200, so an unexpected outbound call is a test failure, not a silent pass.
 * Call QueuedCurlRequest::uninstall() in tearDown(): mocked services outlive
 * the test otherwise.
 */
final class QueuedCurlRequest extends MockCURLRequest
{
    /**
     * @var list<array{status: int, body: string, error?: string}>
     */
    private array $queue = [];

    /**
     * @var list<array{method: string, url: string, body: string, headers: list<string>}>
     */
    public array $sent = [];

    public static function install(): self
    {
        $config = config(App::class);
        $mock   = new self($config, new URI('http://localhost/'), new Response($config), ['http_errors' => false]);
        // Both clients: outboundcurl (pinned, for OIDC and PDQ) has its own
        // tests in PinnedCurlRequestTest; here it answers from the queue too.
        Services::injectMock('curlrequest', $mock);
        Services::injectMock('outboundcurl', $mock);

        return $mock;
    }

    public static function uninstall(): void
    {
        Services::resetSingle('curlrequest');
        Services::resetSingle('outboundcurl');
    }

    /**
     * @param list<mixed>|string $body arrays are sent as JSON
     */
    public function queue(int $status, array|string $body): self
    {
        $this->queue[] = [
            'status' => $status,
            'body'   => is_array($body) ? (string) json_encode($body, JSON_UNESCAPED_SLASHES) : $body,
        ];

        return $this;
    }

    /**
     * The next request fails the way an unreachable host does in CURLRequest
     * (an HTTPException carrying curl's error text).
     */
    public function queueFailure(string $curlError = 'Could not resolve host: idp.internal.example'): self
    {
        $this->queue[] = ['status' => 0, 'body' => '', 'error' => $curlError];

        return $this;
    }

    public function pending(): int
    {
        return count($this->queue);
    }

    protected function sendRequest(array $curlOptions = []): string
    {
        parent::sendRequest($curlOptions);

        $url          = (string) ($curlOptions[CURLOPT_URL] ?? '');
        $this->sent[] = [
            'method'  => (string) ($curlOptions[CURLOPT_CUSTOMREQUEST] ?? 'GET'),
            'url'     => $url,
            'body'    => (string) ($curlOptions[CURLOPT_POSTFIELDS] ?? ''),
            'headers' => array_values((array) ($curlOptions[CURLOPT_HTTPHEADER] ?? [])),
        ];

        $next = array_shift($this->queue);
        if ($next === null) {
            throw new LogicException('Unexpected outbound HTTP request to ' . $url);
        }
        if (isset($next['error'])) {
            throw HTTPException::forCurlError('6', $next['error']);
        }

        return 'HTTP/1.1 ' . $next['status'] . " Test\r\nContent-Type: application/json\r\n\r\n" . $next['body'];
    }
}
