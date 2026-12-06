<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Enums\Role;

/**
 * Who may sign off a service-request approval (ticket_approvals). Supervisors
 * and administrators decide, but never on a request that is for them or that
 * they raised on someone else's behalf: the point of an approval is a second
 * person.
 */
final class Approvals
{
    public const DECIDER_ROLES = Role::MANAGERS;

    /**
     * Why $me may not decide $approval on $ticket, or null when they may.
     *
     * @param array $me       the signed-in user (id, role)
     * @param array $ticket   the ticket row (requester_id)
     * @param array $approval the pending ticket_approvals row (requested_by may be absent or null)
     */
    public static function decisionProblem(array $me, array $ticket, array $approval): ?string
    {
        $myId = (int) ($me['id'] ?? 0);
        if (! in_array($me['role'] ?? '', self::DECIDER_ROLES, true)) {
            return 'Only supervisors and administrators can decide approvals';
        }
        if ($myId > 0 && (int) ($ticket['requester_id'] ?? 0) === $myId) {
            return 'You cannot decide an approval on your own request — another supervisor or administrator must';
        }
        if ($myId > 0 && (int) ($approval['requested_by'] ?? 0) === $myId) {
            return 'You raised this request, so you cannot approve or reject it — another supervisor or administrator must';
        }

        return null;
    }
}
