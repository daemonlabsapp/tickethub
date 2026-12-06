<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use CodeIgniter\API\ResponseTrait;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Shared plumbing for the JSON API: body parsing, error shape, pagination.
 *
 * Every list is {data: [...], page, per_page, total}; every error is
 * {error: "..."} with a meaningful status code. Scoping comes from the token's
 * user through BaseController, exactly as the UI applies it.
 *
 * Responses go through the framework's API ResponseTrait, always as JSON
 * (the Accept header is not negotiated). Its fail() and paginate() are
 * replaced below: TicketHub's error body is just {error}, not the trait's
 * {status, error, messages}, and paginate() takes a row-shaping callback.
 */
abstract class ApiController extends BaseController
{
    use ResponseTrait;

    protected const PER_PAGE_MAX = 100;

    /**
     * Decoded request body, or null when the caller sent JSON that does not parse.
     * Form-encoded callers are tolerated too; the shape is identical either way.
     */
    protected function json(): ?array
    {
        try {
            $body = $this->request->getJSON(true);
        } catch (HTTPException $e) {
            return null;
        }
        if ($body === null && trim((string) $this->request->getBody()) !== ''
            && str_contains(strtolower($this->request->getHeaderLine('Content-Type')), 'json')) {
            return null; // e.g. a bare "null" or a body the framework declined to parse
        }
        if (is_array($body)) {
            return $body;
        }
        // PATCH bodies are not parsed into getPost(); read the raw form body.
        $raw = (string) $this->request->getBody();
        if ($raw !== '' && ! str_contains(strtolower($this->request->getHeaderLine('Content-Type')), 'json')) {
            parse_str($raw, $out);

            return $out;
        }

        return (array) $this->request->getPost();
    }

    /**
     * {error: $message} with this status.
     *
     * @return ResponseInterface
     */
    protected function fail(string $message, int $code)
    {
        return $this->respond(['error' => $message], $code);
    }

    /**
     * $data as the JSON body with this status.
     *
     * @return ResponseInterface
     */
    protected function ok(array $data, int $code = 200)
    {
        return $this->respond($data, $code);
    }

    /**
     * [page, perPage] from the query string, clamped.
     */
    protected function paging(): array
    {
        return [
            max(1, (int) ($this->request->getGet('page') ?: 1)),
            min(static::PER_PAGE_MAX, max(1, (int) ($this->request->getGet('per_page') ?: 25))),
        ];
    }

    /**
     * Paginate a query builder: runs the count, then the page.
     *
     * @param mixed $builder
     */
    protected function paginate($builder, callable $shape, string $orderBy = 'id', string $dir = 'DESC')
    {
        [$page, $perPage] = $this->paging();
        $total            = (int) $builder->countAllResults(false);
        $rows             = $builder->orderBy($orderBy, $dir)->limit($perPage, ($page - 1) * $perPage)->get()->getResultArray();

        return $this->ok([
            'data' => array_map($shape, $rows),
            'page' => $page, 'per_page' => $perPage, 'total' => $total,
        ]);
    }

    protected function isAgent(): bool
    {
        return $this->isAgentRole();
    }

    // Ticket visibility (canSeeTicket, scopeTickets, scopeWhere) comes from
    // BaseController, which applies App\Libraries\TicketAccess for everyone:
    // a requester token sees what the requester sees in the portal, staff
    // tokens keep the group scope.

    protected function canManage(): bool
    {
        return in_array($this->me['role'] ?? '', ['Administrator', 'Supervisor'], true);
    }

    protected function pick(?string $value, array $allowed, ?string $fallback): ?string
    {
        return $value !== null && in_array($value, $allowed, true) ? $value : $fallback;
    }

    /**
     * Small public view of a user for embedding in other resources.
     */
    protected function userRef(?int $id): ?array
    {
        $u = $this->userById($id);

        return $u ? ['id' => (int) $u['id'], 'name' => $u['name'], 'email' => $u['email']] : null;
    }
}
