<?php

declare(strict_types=1);

namespace App\Libraries;

use Throwable;

/**
 * Which SLA policy (Admin → SLA policies, table slas) applies to a priority.
 *
 * A policy carries an explicit priority (slas.priority, one of the TH_PRIORITY
 * keys). Policies without one fall back to the old rule: the priority word
 * appears in the policy name ("Priority 2 — High"). The first match wins, in
 * id order, and an explicit priority always beats a name match.
 *
 * Every place that picks a policy for a ticket goes through here, so the
 * targets the ticket gets and the policy name it shows always agree.
 */
class SlaPolicy
{
    /**
     * The priority words policies can carry.
     */
    public static function priorities(): array
    {
        return defined('TH_PRIORITY') ? array_keys(TH_PRIORITY) : ['Urgent', 'High', 'Medium', 'Low'];
    }

    /**
     * Pure: the policy that applies to $priority among $policies (rows of
     * slas, any order is respected as given), or null.
     */
    public static function pick(array $policies, string $priority): ?array
    {
        if ($priority === '') {
            return null;
        }

        foreach ($policies as $p) {
            if (strcasecmp(trim((string) ($p['priority'] ?? '')), $priority) === 0) {
                return $p;
            }
        }

        foreach ($policies as $p) {
            if (trim((string) ($p['priority'] ?? '')) === '' && self::nameMentions((string) ($p['name'] ?? ''), $priority)) {
                return $p;
            }
        }

        return null;
    }

    /**
     * Pure: the priority a policy name implies, for the backfill. Only when the
     * name mentions exactly one priority word; otherwise null.
     */
    public static function priorityFromName(string $name): ?string
    {
        $found = array_values(array_filter(self::priorities(), static fn ($p) => self::nameMentions($name, $p)));

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * The active policy for a priority, from the database (null when none, or the table is unavailable).
     */
    public static function forPriority(string $priority): ?array
    {
        try {
            $active = db_connect()->table('slas')->where('active', 1)->orderBy('id')->get()->getResultArray();
        } catch (Throwable $e) {
            log_message('error', 'SLA policy lookup failed: {msg}', ['msg' => $e->getMessage()]);

            return null;
        }

        return self::pick($active, $priority);
    }

    /**
     * Whole-word, case-insensitive: "Low" matches "Priority 4 — Low", not "Slow lane".
     */
    private static function nameMentions(string $name, string $priority): bool
    {
        return $priority !== '' && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($priority, '/') . '(?![\p{L}\p{N}])/iu', $name) === 1;
    }
}
