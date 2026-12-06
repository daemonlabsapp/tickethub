<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * The "default team" (setting default_group_id): where tickets go when no
 * routing rule matches, and the team new agents from SSO or LDAP join.
 *
 * The setting can name a team that was never created (a new install) or one
 * that is gone. Every caller goes through here so a missing team never reaches
 * a foreign key.
 */
final class Groups
{
    /**
     * The default team's id: the setting when that team exists, otherwise the
     * first team (and the setting is repaired). With no team at all, null, or
     * with $create a "Service Desk" team is made and becomes the default, so a
     * new install can take its first ticket.
     */
    public static function defaultId(bool $create = false): ?int
    {
        $db = db_connect();
        $id = (int) Settings::get('default_group_id', '0');
        if ($id > 0 && $db->table('groups')->where('id', $id)->countAllResults() > 0) {
            return $id;
        }

        $first = $db->table('groups')->select('id')->orderBy('id')->limit(1)->get()->getRowArray();
        if ($first) {
            $id = (int) $first['id'];
        } elseif ($create) {
            $db->table('groups')->insert(['name' => 'Service Desk', 'description' => '']);
            $id = (int) $db->insertID();
        } else {
            return null;
        }
        Settings::set('default_group_id', (string) $id);

        return $id;
    }

    /**
     * $id when it names an existing team, otherwise null.
     */
    public static function existing(?int $id): ?int
    {
        if (! $id) {
            return null;
        }

        return db_connect()->table('groups')->where('id', $id)->countAllResults() > 0 ? $id : null;
    }
}
