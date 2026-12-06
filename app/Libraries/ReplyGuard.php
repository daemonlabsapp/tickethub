<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * "Someone else is replying" safeguards on the agent ticket page.
 *
 * Presence: while a ticket is open the page polls GET app/tickets/{code}/presence,
 * which records "this agent is viewing (or typing)" in the cache for TTL
 * seconds and answers with the other agents on the same ticket. No table:
 * presence is ephemeral and losing it (cache cleared) costs nothing.
 *
 * Send-time check: the composer carries the newest message id and the status
 * the agent saw. A public reply is held back when a newer public message or a
 * status change has arrived since (see staleness()).
 *
 * The board/staleness functions are pure so they can be unit tested; only
 * record() touches the cache.
 */
final class ReplyGuard
{
    /**
     * Seconds an agent counts as present after their last poll (the page polls every ~20 s).
     */
    public const TTL = 60;

    /**
     * Kinds the requester sees: a newer one of these blocks a public reply.
     */
    public const PUBLIC_KINDS = ['reply', 'description'];

    /**
     * Upper bound on remembered viewers per ticket, so the cache entry stays small.
     */
    private const MAX_ENTRIES = 50;

    // ------------------------------------------------------------ presence

    public static function cacheKey(int $ticketId): string
    {
        return 'th_presence_' . $ticketId;
    }

    /**
     * First word of a display name ("Priya Raman" → "Priya").
     */
    public static function firstName(string $name): string
    {
        $name = trim($name);

        return $name === '' ? '?' : (preg_split('/\s+/u', $name)[0] ?? $name);
    }

    /**
     * Board with this user's entry refreshed and expired entries dropped.
     *
     * @param array<int|string, array{name: string, typing: bool, at: int}> $board
     *
     * @return array<int, array{name: string, typing: bool, at: int}>
     */
    public static function touch(array $board, int $userId, string $name, bool $typing, int $now): array
    {
        $fresh = [];

        foreach ($board as $id => $e) {
            if (is_array($e) && (int) ($e['at'] ?? 0) > $now - self::TTL && (int) $id !== $userId) {
                $fresh[(int) $id] = $e;
            }
        }
        // Newest last, so trimming drops the longest-silent viewers first.
        uasort($fresh, static fn ($a, $b) => (int) $a['at'] <=> (int) $b['at']);
        $fresh          = array_slice($fresh, -(self::MAX_ENTRIES - 1), null, true);
        $fresh[$userId] = ['name' => self::firstName($name), 'typing' => $typing, 'at' => $now];

        return $fresh;
    }

    /**
     * Everyone on the board except $userId whose entry is still live; typing
     * agents first, then by name.
     *
     * @return list<array{name: string, typing: bool}>
     */
    public static function others(array $board, int $userId, int $now): array
    {
        $out = [];

        foreach ($board as $id => $e) {
            if ((int) $id === $userId || ! is_array($e) || (int) ($e['at'] ?? 0) <= $now - self::TTL) {
                continue;
            }
            $out[] = ['name' => (string) ($e['name'] ?? '?'), 'typing' => (bool) ($e['typing'] ?? false)];
        }
        usort($out, static fn ($a, $b) => [$b['typing'], $a['name']] <=> [$a['typing'], $b['name']]);

        return $out;
    }

    /**
     * Record that $me is on ticket $ticketId (typing or not) and return the
     * other agents present.
     *
     * @return list<array{name: string, typing: bool}>
     */
    public static function record(int $ticketId, array $me, bool $typing, ?int $now = null): array
    {
        $now ??= time();
        $cache = cache();
        $key   = self::cacheKey($ticketId);
        $board = $cache->get($key);
        $board = self::touch(is_array($board) ? $board : [], (int) $me['id'], (string) ($me['name'] ?? ''), $typing, $now);
        // Read-modify-write without a lock: two agents polling in the same
        // instant can drop each other's entry for one poll. Presence is a hint,
        // so that is acceptable; the next poll restores it.
        $cache->save($key, $board, self::TTL * 2);

        return self::others($board, (int) $me['id'], $now);
    }

    // --------------------------------------------------- send-time check

    /**
     * The composer's seen_id field: a non-negative integer, or null when absent/garbled.
     */
    public static function parseSeenId(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw >= 0 ? $raw : null;
        }
        if (! is_string($raw) || $raw === '' || ! ctype_digit($raw) || strlen($raw) > 18) {
            return null;
        }

        return (int) $raw;
    }

    /**
     * Has something the agent has not seen arrived since they loaded the page?
     *
     * $since are the ticket's messages with an id above $seenId (any kind, any
     * order). A newer public message wins over a status change, since that is
     * what the reply would talk past. A form without the marker ($seenId null:
     * a page rendered before this feature, another client) is never blocked,
     * and neither is an unknown/empty $seenStatus.
     *
     * @param list<array{id: int|string, kind: string, user_id: int|string|null}> $since
     *
     * @return array{type: 'reply', id: int, user_id: int|null}|array{type: 'status', status: string}|null
     */
    public static function staleness(?int $seenId, ?string $seenStatus, string $currentStatus, array $since): ?array
    {
        if ($seenId === null) {
            return null;
        }
        $newest = null;

        foreach ($since as $m) {
            $id = (int) ($m['id'] ?? 0);
            if ($id > $seenId && in_array($m['kind'] ?? '', self::PUBLIC_KINDS, true) && ($newest === null || $id > $newest['id'])) {
                $newest = ['type' => 'reply', 'id' => $id, 'user_id' => isset($m['user_id']) && $m['user_id'] !== '' ? (int) $m['user_id'] : null];
            }
        }
        if ($newest !== null) {
            return $newest;
        }
        if ($seenStatus !== null && $seenStatus !== '' && $seenStatus !== $currentStatus) {
            return ['type' => 'status', 'status' => $currentStatus];
        }

        return null;
    }
}
