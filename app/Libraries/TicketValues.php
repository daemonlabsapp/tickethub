<?php

namespace App\Libraries;

use Throwable;

/**
 * The closed lists a new ticket's priority, type, category and source must
 * come from, and the defaults used when a field is left out. Shared by the
 * New ticket form (TicketsController::create) and POST api/tickets.
 *
 * Categories are admin-managed (App\Libraries\Categories): a new ticket may
 * use an active one only. The default category is the one picked in Admin →
 * Categories (setting `default_category`, initially DEFAULTS['category']);
 * if that one has been deactivated or removed, the first active one is used.
 */
final class TicketValues
{
    /**
     * tickets.type is ENUM('Incident','Service request').
     */
    public const TYPES = ['Incident', 'Service request'];

    /**
     * Used when the field is omitted (missing, null or empty). 'category' is only the starting choice: see defaultCategory().
     */
    public const DEFAULTS = ['priority' => 'Medium', 'type' => 'Incident', 'category' => 'Software', 'source' => 'Portal'];

    /**
     * Settings key holding the admin's default category.
     */
    public const DEFAULT_CATEGORY_KEY = 'default_category';

    /**
     * The allowed values for one field.
     */
    public static function allowed(string $field): array
    {
        helper('tickethub');

        return match ($field) {
            'priority' => array_keys(TH_PRIORITY),
            'type'     => self::TYPES,
            'category' => th_categories(),
            'source'   => TH_SOURCES,
            default    => [],
        };
    }

    /**
     * The category a ticket gets when none is given: always an active one.
     */
    public static function defaultCategory(): string
    {
        helper('tickethub');

        try {
            $configured = Settings::get(self::DEFAULT_CATEGORY_KEY, self::DEFAULTS['category']);
        } catch (Throwable) {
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
