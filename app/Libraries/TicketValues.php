<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Enums\TicketStatus;
use CodeIgniter\Database\Exceptions\DatabaseException;

/**
 * The closed lists a ticket's status, priority, type, category and source
 * must come from, and the defaults used when a field is left out. Shared by
 * the New ticket form (TicketsController::create), POST api/tickets, the
 * field edits on the ticket page and PATCH api/tickets, and the validation
 * rules of App\Models\TicketModel, so there is one copy of each list.
 *
 * Categories are admin-managed (App\Libraries\Categories): a new ticket may
 * use an active one only, and an edit may also keep the ticket's current
 * (perhaps since deactivated) one. The default category is the one picked in
 * Admin → Categories (setting `default_category`, initially
 * DEFAULTS['category']); if that one has been deactivated or removed, the
 * first active one is used.
 */
final class TicketValues
{
    /**
     * tickets.type is ENUM('Incident','Service request').
     */
    public const TYPES = ['Incident', 'Service request'];

    /**
     * Sources only the system sets (never offered on a form): POST api/tickets files as 'API'.
     */
    public const SYSTEM_SOURCES = ['API'];

    /**
     * Used when the field is omitted (missing, null or empty). 'category' is only the starting choice: see defaultCategory().
     */
    public const DEFAULTS = ['priority' => 'Medium', 'type' => 'Incident', 'category' => 'Software', 'source' => 'Portal'];

    /**
     * Settings key holding the admin's default category.
     */
    public const DEFAULT_CATEGORY_KEY = 'default_category';

    /**
     * The allowed values for one field, as a person may choose them.
     * 'stored_source' is every source a ticket row may carry (the form's
     * choices plus SYSTEM_SOURCES).
     *
     * @return list<string>
     */
    public static function allowed(string $field): array
    {
        helper('tickethub');

        return match ($field) {
            'status'        => TicketStatus::values(),
            'priority'      => array_keys(TH_PRIORITY),
            'type'          => self::TYPES,
            'category'      => th_categories(),
            'source'        => TH_SOURCES,
            'stored_source' => array_merge(TH_SOURCES, self::SYSTEM_SOURCES),
            default         => [],
        };
    }

    /**
     * The allowed values when editing $ticket: as allowed(), except that the
     * ticket may keep the category it has (which may have been deactivated
     * since it was filed).
     *
     * @return list<string>
     */
    public static function allowedFor(string $field, array $ticket): array
    {
        $list = self::allowed($field);
        if ($field === 'category' && isset($ticket['category']) && ! in_array((string) $ticket['category'], $list, true)) {
            $list[] = (string) $ticket['category'];
        }

        return $list;
    }

    /**
     * The category a ticket gets when none is given: always an active one.
     */
    public static function defaultCategory(): string
    {
        helper('tickethub');

        try {
            $configured = Settings::get(self::DEFAULT_CATEGORY_KEY, self::DEFAULTS['category']);
        } catch (DatabaseException) {
            // No database to ask (the unit tests run without one): the built-in default.
            $configured = self::DEFAULTS['category'];
        }

        return self::pickDefault($configured, th_categories());
    }

    /**
     * Pure: $configured if it is on the active list, else the first active
     * category, else (nothing active, which the admin screen prevents) the
     * built-in default.
     *
     * @param list<string> $active
     */
    public static function pickDefault(string $configured, array $active): string
    {
        if ($configured !== '' && in_array($configured, $active, true)) {
            return $configured;
        }

        return $active[0] ?? self::DEFAULTS['category'];
    }

    /**
     * Take $fields from $in, filling defaults for omitted ones. Returns
     * [values, null] or [partial values, the first field whose value is not
     * on its list].
     *
     * @return array{0: array<string,string>, 1: string|null}
     */
    public static function resolve(array $in, array $fields = ['priority', 'type', 'category', 'source']): array
    {
        $lists    = [];
        $defaults = self::DEFAULTS;

        foreach ($fields as $field) {
            $lists[$field] = self::allowed($field);
        }
        if (in_array('category', $fields, true)) {
            $defaults['category'] = self::defaultCategory();
        }

        return self::resolveWith($in, $fields, $lists, $defaults);
    }

    /**
     * Pure version of resolve() with the lists and defaults passed in.
     *
     * @param array<string,list<string>> $lists
     * @param array<string,string>       $defaults
     *
     * @return array{0: array<string,string>, 1: string|null}
     */
    public static function resolveWith(array $in, array $fields, array $lists, array $defaults): array
    {
        $out = [];

        foreach ($fields as $field) {
            $v = $in[$field] ?? null;
            if ($v === null || $v === '') {
                $out[$field] = $defaults[$field] ?? self::DEFAULTS[$field] ?? '';

                continue;
            }
            if (! is_string($v) || ! in_array($v, $lists[$field] ?? [], true)) {
                return [$out, $field];
            }
            $out[$field] = $v;
        }

        return [$out, null];
    }

    /**
     * "priority must be one of Urgent, High, Medium, Low"
     */
    public static function message(string $field): string
    {
        return $field . ' must be one of ' . implode(', ', self::allowed($field));
    }
}
