<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * A ticket's status, as stored in tickets.status (ENUM('New','Open','Pending',
 * 'Resolved','Closed')). The backing values are the stored strings.
 *
 * Not to be confused with the other states that use some of the same words:
 * approval rows ('Pending', 'Approved', 'Rejected'), changes ('Awaiting
 * approval', …) and problems ('Resolved', …) have their own lists.
 *
 * Open states (New, Open, Pending) still need work; finished ones (Resolved,
 * Closed) do not. Pending also pauses the SLA clock.
 */
enum TicketStatus: string
{
    case New      = 'New';
    case Open     = 'Open';
    case Pending  = 'Pending';
    case Resolved = 'Resolved';
    case Closed   = 'Closed';

    /**
     * The open states, as stored (TH_OPEN_STATES is this list).
     */
    public const OPEN_STATES = [self::New->value, self::Open->value, self::Pending->value];

    /**
     * The finished states, as stored.
     */
    public const FINISHED_STATES = [self::Resolved->value, self::Closed->value];

    /**
     * Every status, as stored, in the column's order.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $s): string => $s->value, self::cases());
    }

    /**
     * @return list<string>
     */
    public static function open(): array
    {
        return self::OPEN_STATES;
    }

    /**
     * @return list<string>
     */
    public static function finished(): array
    {
        return self::FINISHED_STATES;
    }

    /**
     * Whether a stored status is an open one (New, Open, Pending).
     */
    public static function isOpen(?string $status): bool
    {
        return in_array($status, self::OPEN_STATES, true);
    }

    /**
     * Whether a stored status is a finished one (Resolved, Closed).
     */
    public static function isFinished(?string $status): bool
    {
        return in_array($status, self::FINISHED_STATES, true);
    }
}
