<?php

namespace App\Libraries;

/**
 * The closed lists a new ticket's priority, type, category and source must
 * come from, and the defaults used when a field is left out. Shared by the
 * New ticket form (TicketsController::create) and POST api/tickets.
 */
final class TicketValues
{
    /** tickets.type is ENUM('Incident','Service request'). */
    public const TYPES = ['Incident', 'Service request'];

    /** Used when the field is omitted (missing, null or empty). */
    public const DEFAULTS = ['priority' => 'Medium', 'type' => 'Incident', 'category' => 'Software', 'source' => 'Portal'];

    /** The allowed values for one field. */
    public static function allowed(string $field): array
    {
        helper('tickethub');

        return match ($field) {
            'priority' => array_keys(TH_PRIORITY),
            'type'     => self::TYPES,
            'category' => TH_CATEGORIES,
            'source'   => TH_SOURCES,
            default    => [],
        };
    }

    /**
     * Pure apart from the lists above: take $fields from $in, filling defaults
     * for omitted ones. Returns [values, null] or [partial values, the first
     * field whose value is not on its list].
     *
     * @return array{0: array<string,string>, 1: string|null}
     */
    public static function resolve(array $in, array $fields = ['priority', 'type', 'category', 'source']): array
    {
        $out = [];
        foreach ($fields as $field) {
            $v = $in[$field] ?? null;
            if ($v === null || $v === '') {
                $out[$field] = self::DEFAULTS[$field];

                continue;
            }
            if (! is_string($v) || ! in_array($v, self::allowed($field), true)) {
                return [$out, $field];
            }
            $out[$field] = $v;
        }

        return [$out, null];
    }

    /** "priority must be one of Urgent, High, Medium, Low" */
    public static function message(string $field): string
    {
        return $field . ' must be one of ' . implode(', ', self::allowed($field));
    }
}
