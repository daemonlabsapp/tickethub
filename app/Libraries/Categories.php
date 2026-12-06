<?php

namespace App\Libraries;

use Throwable;

/**
 * Ticket categories, managed in Admin → Ticket setup → Categories and stored
 * in `ticket_categories`. Read through th_categories(); cached for the
 * request. Before the table exists (a fresh install that has not migrated
 * yet) the built-in TH_CATEGORIES list is used instead.
 */
final class Categories
{
    public const MAX_LENGTH = 40; // tickets.category is VARCHAR(40)

    /**
     * @var list<array{id:int,name:string,position:int,active:bool}>|null
     */
    private static ?array $rows = null;

    /**
     * Forget the cached list (after a change, or between tests).
     */
    public static function flush(): void
    {
        self::$rows = null;
    }

    /**
     * True once the migration has created the table.
     */
    public static function ready(): bool
    {
        try {
            return db_connect()->tableExists('ticket_categories');
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Every row ordered by position, or [] when the table is missing/unreadable.
     *
     * @return list<array{id:int,name:string,position:int,active:bool}>
     */
    public static function rows(): array
    {
        if (self::$rows !== null) {
            return self::$rows;
        }
        $rows = [];

        try {
            if (self::ready()) {
                foreach (db_connect()->table('ticket_categories')->orderBy('position')->orderBy('id')->get()->getResultArray() as $r) {
                    $rows[] = ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'position' => (int) $r['position'], 'active' => (bool) $r['active']];
                }
            }
        } catch (Throwable $e) {
            log_message('error', 'Ticket categories could not be read: {msg}', ['msg' => $e->getMessage()]);
            $rows = [];
        }

        return self::$rows = $rows;
    }

    /**
     * Category names in order. $activeOnly = false adds the deactivated ones
     * (ticket filters, existing tickets).
     *
     * @return list<string>
     */
    public static function names(bool $activeOnly = true): array
    {
        $rows = self::rows();
        if ($rows === []) {
            helper('tickethub');

            return TH_CATEGORIES;
        }
        $out = [];

        foreach ($rows as $r) {
            if (! $activeOnly || $r['active']) {
                $out[] = $r['name'];
            }
        }

        return $out;
    }

    /**
     * A name typed by an admin, tidied (trimmed, inner whitespace collapsed),
     * or null when it is empty, too long or uses characters outside letters,
     * digits, spaces and & / . , ( ) + -. Category names end up in attributes
     * and CSV exports, so quotes and angle brackets are refused outright.
     */
    public static function cleanName(string $name): ?string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '' || mb_strlen($name) > self::MAX_LENGTH) {
            return null;
        }
        if (! preg_match('/^[\p{L}\p{N}][\p{L}\p{N} &\/.,()+-]*$/u', $name)) {
            return null;
        }

        return $name;
    }

    /**
     * The id list with $id swapped one step up or down; unchanged at the ends
     * or when $id is not in the list.
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    public static function moved(array $ids, int $id, string $direction): array
    {
        $ids = array_values($ids);
        $i   = array_search($id, $ids, true);
        if ($i === false) {
            return $ids;
        }
        $j = $direction === 'up' ? $i - 1 : $i + 1;
        if ($j < 0 || $j >= count($ids)) {
            return $ids;
        }
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];

        return $ids;
    }

    /**
     * Rewrite one automation's conditions JSON for a renamed category.
     * `equals` / `not_equals` conditions on the old name get the new one.
     * Pattern conditions (contains, starts with…) are left alone, but the rule
     * is flagged when the rename changes what they match.
     *
     * @return array{0: string|null, 1: bool} [new JSON or null if unchanged, needs a manual look]
     */
    public static function renameInConditions(string $json, string $old, string $new): array
    {
        $conditions = json_decode($json, true);
        if (! is_array($conditions)) {
            return [null, false];
        }
        $oldL    = mb_strtolower($old);
        $newL    = mb_strtolower($new);
        $changed = false;
        $review  = false;

        foreach ($conditions as $k => $c) {
            if (! is_array($c) || ($c['field'] ?? '') !== 'category') {
                continue;
            }
            $op = (string) ($c['op'] ?? '');
            $v  = mb_strtolower(trim((string) ($c['value'] ?? '')));
            if (in_array($op, ['equals', 'not_equals'], true)) {
                if ($v === $oldL && (string) $c['value'] !== $new) {
                    $conditions[$k]['value'] = $new;
                    $changed                 = true;
                }

                continue;
            }
            $hit = static fn (string $a): bool => match ($op) {
                'contains'     => $v !== '' && str_contains($a, $v),
                'not_contains' => ! str_contains($a, $v),
                'starts_with'  => $v !== '' && str_starts_with($a, $v),
                default        => false,
            };
            if ($hit($oldL) !== $hit($newL)) {
                $review = true;
            }
        }

        return [$changed ? json_encode(array_values($conditions)) : null, $review];
    }
}
