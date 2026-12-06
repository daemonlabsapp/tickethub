<?php

namespace App\Libraries;

/**
 * Which tickets a person in the requester's seat may see.
 *
 * The one rule behind every requester-facing door: the portal (list, ticket
 * page, search, replies), file downloads, requester API tokens and replies by
 * email. A requester always sees their own tickets. When their organization
 * has "Members can see each other's tickets" switched on, they also see every
 * ticket raised by someone in the same organization.
 *
 * Nothing here is cached: the organization switch and membership are read on
 * every call, so switching the option off (or moving someone out of the
 * organization) takes the access away on the very next request.
 *
 * Staff are held to the group scope (BaseController::canSeeTicket); the
 * organization option never widens it, so for them this is "own tickets only".
 * What a requester sees inside a ticket (no internal notes, no system chatter)
 * is th_requester_visible(), the same for colleagues as for the requester.
 */
final class TicketAccess
{
    public const AGENT_ROLES = ['Administrator', 'Supervisor', 'Agent'];

    /**
     * scope(): only the person's own tickets.
     */
    public const MINE = 'mine';

    /**
     * scope(): everything they may see (their own, plus the organization's when shared).
     */
    public const ALL = 'all';

    /**
     * The pure rule. $sharedOrgId is the viewer's organization when it shares
     * tickets (else 0); $requesterOrgId is the ticket requester's organization.
     */
    public static function allows(int $viewerId, int $sharedOrgId, int $requesterId, ?int $requesterOrgId): bool
    {
        if ($viewerId <= 0 || $requesterId <= 0) {
            return false;
        }
        if ($requesterId === $viewerId) {
            return true;
        }

        return $sharedOrgId > 0 && $requesterOrgId === $sharedOrgId;
    }

    /**
     * Is this person the ticket's own requester? (Rating and reopening are theirs alone.)
     */
    public static function isRequester(array $user, array $ticket): bool
    {
        $uid = (int) ($user['id'] ?? 0);

        return $uid > 0 && (int) ($ticket['requester_id'] ?? 0) === $uid;
    }

    /**
     * The organization whose tickets this person may see besides their own,
     * or 0. Read fresh from the database: an active, non-staff member of an
     * organization that has sharing switched on.
     */
    public static function sharedOrgId(array $user): int
    {
        $uid = (int) ($user['id'] ?? 0);
        if ($uid <= 0) {
            return 0;
        }
        $row = db_connect()->query(
            'SELECT o.id, u.role FROM users u JOIN organizations o ON o.id = u.org_id
              WHERE u.id = ? AND u.active = 1 AND o.share_tickets = 1',
            [$uid],
        )->getRowArray();
        if (! $row || in_array($row['role'], self::AGENT_ROLES, true)) {
            return 0;
        }

        return (int) $row['id'];
    }

    /**
     * May this person, as a requester, see this ticket?
     */
    public static function requesterCanSee(array $user, array $ticket): bool
    {
        $uid = (int) ($user['id'] ?? 0);
        $rid = (int) ($ticket['requester_id'] ?? 0);
        if (self::isRequester($user, $ticket)) {
            return true;
        }
        $shared = self::sharedOrgId($user);
        if ($shared === 0 || $rid <= 0) {
            return false;
        }
        $requester = db_connect()->table('users')->select('org_id')->where('id', $rid)->get()->getRowArray();

        return self::allows($uid, $shared, $rid, isset($requester['org_id']) ? (int) $requester['org_id'] : null);
    }

    /**
     * Filter loaded ticket rows down to what this person may see as a requester.
     */
    public static function filter(array $user, array $tickets): array
    {
        $uid     = (int) ($user['id'] ?? 0);
        $shared  = self::sharedOrgId($user);
        $members = $shared > 0 ? array_flip(self::memberIds($shared)) : [];

        return array_values(array_filter($tickets, static function ($t) use ($uid, $shared, $members) {
            $rid = (int) ($t['requester_id'] ?? 0);

            return self::allows($uid, $shared, $rid, isset($members[$rid]) ? $shared : null);
        }));
    }

    /**
     * The same rule as a WHERE clause on a tickets query builder. $which is
     * self::MINE (own tickets only) or self::ALL. $alias is the table alias, if any.
     *
     * @param mixed $builder
     */
    public static function scope($builder, array $user, string $alias = '', string $which = self::ALL)
    {
        $p   = $alias !== '' ? $alias . '.' : '';
        $uid = (int) ($user['id'] ?? 0);
        $org = $which === self::MINE ? 0 : self::sharedOrgId($user);
        if ($org > 0) {
            // $org is an int from the database, so it is safe inline.
            return $builder->groupStart()
                ->where($p . 'requester_id', $uid)
                ->orWhere($p . 'requester_id IN (SELECT id FROM users WHERE org_id = ' . $org . ')', null, false)
                ->groupEnd();
        }

        return $builder->where($p . 'requester_id', $uid);
    }

    /**
     * User ids in an organization.
     */
    private static function memberIds(int $orgId): array
    {
        return array_map('intval', array_column(
            db_connect()->table('users')->select('id')->where('org_id', $orgId)->get()->getResultArray(),
            'id',
        ));
    }
}
