<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Enums\Role;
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

    /**
     * The signed-in user ($this->me in every controller, `$me` in every
     * view): the profile columns plus their own language preference. No
     * credentials and no sign-in state; the pages that need those read them
     * for the one account (AccountController, AuthController's 2FA step).
     */
    public const SELF_COLUMNS = [...self::COLUMNS, 'locale'];

    public const STAFF_ROLES = Role::STAFF;

    /**
     * The profile columns as a select list.
     */
    private static function columns(): string
    {
        return implode(', ', self::COLUMNS);
    }

    /**
     * One account as the signed-in user sees itself (SELF_COLUMNS), or null.
     *
     * @return array<string, mixed>|null
     */
    public static function self(BaseConnection $db, int $id): ?array
    {
        return $db->table('users')->select(implode(', ', self::SELF_COLUMNS))->where('id', $id)->get()->getRowArray();
    }

    /**
     * Everyone, keyed by id.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function all(BaseConnection $db): array
    {
        $out = [];

        foreach ($db->table('users')->select(self::columns())->get()->getResultArray() as $u) {
            $out[(int) $u['id']] = $u;
        }

        return $out;
    }

    /**
     * Administrators, supervisors and agents, active or not, by id.
     */
    public static function staff(BaseConnection $db): array
    {
        return $db->table('users')->select(self::columns())
            ->whereIn('role', self::STAFF_ROLES)->orderBy('id')->get()->getResultArray();
    }

    /**
     * Active administrators, supervisors and agents, by name: who can take work.
     */
    public static function activeStaff(BaseConnection $db): array
    {
        return $db->table('users')->select(self::columns())
            ->whereIn('role', self::STAFF_ROLES)->where('active', 1)->orderBy('name')->get()->getResultArray();
    }

    /**
     * Requesters, active or not, by name.
     */
    public static function requesters(BaseConnection $db): array
    {
        return $db->table('users')->select(self::columns())
            ->where('role', Role::Requester->value)->orderBy('name')->get()->getResultArray();
    }
}
