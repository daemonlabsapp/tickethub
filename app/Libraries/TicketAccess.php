<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Enums\Role;
use CodeIgniter\Database\BaseBuilder;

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
 * Staff (agents, supervisors, administrators) are held to the group scope
 * instead: staffCanSee() / staffScope(). Administrators see every ticket;
 * agents and supervisors see their own group's queue plus anything assigned
 * to them directly. The organization option never widens that. canSee() and
 * visibleScope() pick the right rule from the person's role, and are what the
 * workspace, the dashboard, reports, search and the API all use.
 *
 * What a requester sees inside a ticket (no internal notes, no system chatter)
 * is th_requester_visible(), the same for colleagues as for the requester.
 */
final class TicketAccess
{
    public const AGENT_ROLES = Role::STAFF;

    /**
     * scope(): only the person's own tickets.
     */
    public const MINE = 'mine';

    /**
     * scope(): everything they may see (their own, plus the organization's when shared).
     */
    public const ALL = 'all';

    /**
     * Is this person staff (sees tickets by group scope rather than as a requester)?
     */
    public static function isStaff(?array $user): bool
    {
        return $user !== null && in_array($user['role'] ?? '', self::AGENT_ROLES, true);
    }

    /**
     * May this person see this ticket at all? Staff by the group scope,
     * everyone else as a requester. Nobody signed in sees nothing.
     */
    public static function canSee(?array $user, array $ticket): bool
    {
        if ($user === null || (int) ($user['id'] ?? 0) <= 0) {
            return false;
        }

        return self::isStaff($user) ? self::staffCanSee($user, $ticket) : self::requesterCanSee($user, $ticket);
    }

    /**
     * The staff rule: administrators see everything; agents and supervisors
     * see their own group's queue plus anything assigned to them.
     */
    public static function staffCanSee(array $user, array $ticket): bool
    {
        if (($user['role'] ?? '') === Role::Administrator->value) {
            return true;
        }
        $group = (int) ($user['group_id'] ?? 0);

        return ($group > 0 && (int) ($ticket['group_id'] ?? 0) === $group)
            || (int) ($ticket['agent_id'] ?? 0) === (int) ($user['id'] ?? 0);
    }

    /**
     * The staff rule as a WHERE clause on a tickets query builder. $alias is
     * the table alias, if any.
     */
    public static function staffScope(BaseBuilder $builder, array $user, string $alias = ''): BaseBuilder
    {
        if (($user['role'] ?? '') === Role::Administrator->value) {
            return $builder;
        }
        $p     = $alias !== '' ? $alias . '.' : '';
        $group = (int) ($user['group_id'] ?? 0);
        $builder->groupStart()->where($p . 'agent_id', (int) ($user['id'] ?? 0));
        if ($group > 0) {
            $builder->orWhere($p . 'group_id', $group);
        }

        return $builder->groupEnd();
    }

    /**
     * canSee() as a WHERE clause: the staff scope or the requester scope,
     * whichever applies to this person. Nobody signed in matches nothing.
     */
    public static function visibleScope(BaseBuilder $builder, ?array $user, string $alias = ''): BaseBuilder
    {
        if ($user === null || (int) ($user['id'] ?? 0) <= 0) {
            return $builder->where('1 = 0', null, false);
        }

        return self::isStaff($user) ? self::staffScope($builder, $user, $alias) : self::scope($builder, $user, $alias);
    }

    /**
     * Filter loaded ticket rows down to what canSee() allows.
     */
    public static function filterVisible(?array $user, array $tickets): array
    {
        if ($user === null) {
            return [];
        }
        if (! self::isStaff($user)) {
            return self::filter($user, $tickets);
        }

        return array_values(array_filter($tickets, static fn ($t) => self::staffCanSee($user, $t)));
    }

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
        $requester = db_connect()->table('users')->select('org_id, role')->where('id', $rid)->get()->getRowArray();
        // Sharing is between requesters: a ticket raised by a staff member who
        // happens to be in the organization is not the organization's.
        if (($requester['role'] ?? '') !== Role::Requester->value) {
            return false;
        }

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
     */
    public static function scope(BaseBuilder $builder, array $user, string $alias = '', string $which = self::ALL): BaseBuilder
    {
        $p   = $alias !== '' ? $alias . '.' : '';
        $uid = (int) ($user['id'] ?? 0);
        $org = $which === self::MINE ? 0 : self::sharedOrgId($user);
        if ($org > 0) {
            // $org is an int from the database, so it is safe inline.
            return $builder->groupStart()
                ->where($p . 'requester_id', $uid)
                ->orWhere($p . 'requester_id IN (SELECT id FROM users WHERE org_id = ' . $org . " AND role = 'Requester')", null, false)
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
            db_connect()->table('users')->select('id')->where('org_id', $orgId)->where('role', Role::Requester->value)->get()->getResultArray(),
            'id',
        ));
    }
}
