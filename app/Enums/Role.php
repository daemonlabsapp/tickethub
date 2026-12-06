<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * A user's role, as stored in users.role (ENUM('Administrator','Supervisor',
 * 'Agent','Requester')). The backing values are the stored strings, so
 * `Role::Agent->value` can go straight into a query or be compared with a row.
 *
 * Staff (Administrator, Supervisor, Agent) work in /app; requesters use the
 * portal. Managers (Administrator, Supervisor) also decide approvals and run
 * the shared parts of the desk: announcements, templates, the catalogue,
 * assets, problems and changes.
 */
enum Role: string
{
    case Administrator = 'Administrator';
    case Supervisor    = 'Supervisor';
    case Agent         = 'Agent';
    case Requester     = 'Requester';

    /**
     * The staff roles, as stored (for whereIn() and constant lists).
     */
    public const STAFF = [self::Administrator->value, self::Supervisor->value, self::Agent->value];

    /**
     * The managing roles, as stored.
     */
    public const MANAGERS = [self::Administrator->value, self::Supervisor->value];

    /**
     * Every role, as stored, in the column's order.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $r): string => $r->value, self::cases());
    }

    /**
     * @return list<string>
     */
    public static function staff(): array
    {
        return self::STAFF;
    }

    /**
     * @return list<string>
     */
    public static function managers(): array
    {
        return self::MANAGERS;
    }

    /**
     * Whether a stored role is a staff one (Administrator, Supervisor, Agent).
     */
    public static function isStaff(?string $role): bool
    {
        return in_array($role, self::STAFF, true);
    }

    /**
     * Whether a stored role is a managing one (Administrator, Supervisor).
     */
    public static function isManager(?string $role): bool
    {
        return in_array($role, self::MANAGERS, true);
    }
}
