<?php

declare(strict_types=1);

namespace Tests\Support;

use CodeIgniter\Test\TestResponse;

/**
 * Helpers for JSON API feature tests (use in a FeatureTestCase).
 *
 *   $t = $this->token(7);                       plaintext bearer token for user 7
 *   $this->api($t)->get('api/users');           GET with the token
 *   $this->apiJson($t)->patch('api/x', [...]);  JSON body
 *   $this->body($result)                        decoded JSON (asserted to be JSON)
 */
trait ApiRequests
{
    /**
     * Issue a token for a user; only its sha256 is stored, as the admin UI does.
     */
    protected function token(int $userId, ?string $expiresAt = null): string
    {
        $plain = bin2hex(random_bytes(32));
        $this->db->table('api_tokens')->insert([
            'user_id'    => $userId, 'name' => 'phpunit-' . $userId, 'token_hash' => hash('sha256', $plain),
            'expires_at' => $expiresAt, 'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $plain;
    }

    protected function tokenId(string $plain): int
    {
        return (int) $this->db->table('api_tokens')->where('token_hash', hash('sha256', $plain))->get()->getRow()->id;
    }

    protected function api(string $token): self
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $token]);
    }

    protected function apiJson(string $token): self
    {
        return $this->api($token)->withBodyFormat('json');
    }

    protected function body(TestResponse $result): array
    {
        $decoded = json_decode((string) $result->response()->getBody(), true);
        $this->assertIsArray($decoded, 'Response is not JSON: ' . $result->response()->getBody());

        return $decoded;
    }

    /**
     * Status and the {error: "..."} message in one go.
     */
    protected function assertApiError(TestResponse $result, int $status, string $message): void
    {
        $result->assertStatus($status);
        $this->assertSame($message, $this->body($result)['error'] ?? null);
    }

    /**
     * Every list endpoint answers {data, page, per_page, total}.
     */
    protected function assertPage(TestResponse $result, int $page, int $perPage, int $total): array
    {
        $result->assertStatus(200);
        $body = $this->body($result);

        foreach (['data', 'page', 'per_page', 'total'] as $key) {
            $this->assertArrayHasKey($key, $body);
        }
        $this->assertSame([$page, $perPage, $total], [$body['page'], $body['per_page'], $body['total']]);
        $this->assertIsList($body['data']);
        $this->assertLessThanOrEqual($perPage, count($body['data']));

        return $body['data'];
    }
}
