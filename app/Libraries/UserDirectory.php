<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;

/**
 * Lists of people for views, pickers and API shapes: profile columns only.
 *
 * These lists end up in page data, view templates and JSON, so they never
 * carry credentials or sign-in state — password_hash, totp_secret,
 * totp_recovery, remember_selector/validator/expires, session_epoch and the
 * like stay in the database. Code that needs one of those (sign-in, the
 * security page) reads it for the one account it is working on.
 */
final class UserDirectory
{
    /**
     * Every column a list of people is used for: names and avatars, contact
     * details on the requester panel and in the people picker, role and group
     * for assignment and workload, org for the people admin and sharing.
     */
    public const COLUMNS = ['id', 'name', 'email', 'role', 'title', 'group_id', 'dept', 'site', 'phone', 'color', 'active', 'org_id'];

    public const STAFF_ROLES = ['Administrator', 'Supervisor', 'Agent'];

    /**
     * The profile columns as a select list (only those this schema has:
     * org_id arrives with the organizations migration).
     */
    public static function columns(BaseConnection $db): string
    {
        return implode(', ', array_intersect(self::COLUMNS, $db->getFieldNames('users')));
    }

    /**
     * Everyone, keyed by id.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function all(BaseConnection $db): array
    {
        $out = [];

        foreach ($db->table('users')->select(self::columns($db))->get()->getResultArray() as $u) {
            $out[(int) $u['id']] = $u;
        }

        return $out;
    }

    /**
     * Administrators, supervisors and agents, active or not, by id.
     */
    public static function staff(BaseConnection $db): array
    {
        return $db->table('users')->select(self::columns($db))
            ->whereIn('role', self::STAFF_ROLES)->orderBy('id')->get()->getResultArray();
    }

    /**
     * Active administrators, supervisors and agents, by name: who can take work.
     */
    public static function activeStaff(BaseConnection $db): array
    {
        return $db->table('users')->select(self::columns($db))
            ->whereIn('role', self::STAFF_ROLES)->where('active', 1)->orderBy('name')->get()->getResultArray();
    }

    /**
     * Requesters, active or not, by name.
     */
    public static function requesters(BaseConnection $db): array
    {
        return $db->table('users')->select(self::columns($db))
            ->where('role', 'Requester')->orderBy('name')->get()->getResultArray();
    }
}
