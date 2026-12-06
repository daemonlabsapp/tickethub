<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Enums\Role;
use App\Models\UserModel;

/**
 * Email lookups that are safe against the column collation.
 *
 * users.email uses an accent- and case-insensitive collation, so a plain
 * WHERE email = ? treats "maya@tickethüb.co" and "maya@tickethub.co" as the
 * same address. That is fine — useful, even — for refusing to create a
 * look-alike account, but it must never decide *which* account a sign-in,
 * a password reset or an inbound email belongs to: an attacker who owns the
 * look-alike domain would otherwise be handed the real account.
 *
 * byEmail() only returns a row whose stored address matches the input
 * exactly (case-insensitively, byte for byte otherwise). emailTaken() keeps
 * the loose collation on purpose, for "would this collide?" checks.
 *
 * Also the one place accounts are matched to, or created for, an identity
 * from single sign-on or the directory (provision(), mappedRoleChange()).
 */
class Users
{
    /*
     * Why provision() refused a sign-in; each caller words it for its own provider:
     * a look-alike of an existing address; the account is bound to another
     * identity; an Administrator not yet linked to this provider; an unconfirmed
     * email and an existing account / no account; no account and creating
     * accounts is switched off; the identity's details fail validation.
     */
    public const REFUSED_CONFLICT          = 'conflict';
    public const REFUSED_REBIND            = 'rebind';
    public const REFUSED_ADMIN_LINK        = 'admin_link';
    public const REFUSED_UNVERIFIED_LINK   = 'unverified_link';
    public const REFUSED_UNVERIFIED_CREATE = 'unverified_create';
    public const REFUSED_CREATE_OFF        = 'create_off';
    public const REFUSED_INVALID           = 'invalid';

    /**
     * Where each provider's own stable id for the person is kept: Entra's
     * directory object id, or "<oidc|saml>|<issuer>|<subject>". LDAP has none;
     * a directory account is recognised by auth_provider = 'ldap'.
     */
    private const SUBJECT_COLUMN = ['azure' => 'azure_oid', 'oidc' => 'sso_subject', 'saml' => 'sso_subject'];

    /**
     * Prefix of the audit actions. Entra's were "sso.*" before the other
     * providers existed; they keep that name so the audit trail stays continuous.
     */
    private const AUDIT_PREFIX = ['azure' => 'sso', 'ldap' => 'ldap', 'oidc' => 'oidc', 'saml' => 'saml'];

    private const LOG_LABEL = ['azure' => 'Azure SSO', 'ldap' => 'LDAP', 'oidc' => 'OIDC', 'saml' => 'SAML'];

    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email), 'UTF-8');
    }

    /**
     * The account whose email is exactly this address, or null.
     */
    public static function byEmail(string $email, bool $activeOnly = false): ?array
    {
        $want = self::normalize($email);
        if ($want === '') {
            return null;
        }
        $q = db_connect()->table('users')->where('email', $want);
        if ($activeOnly) {
            $q->where('active', 1);
        }

        foreach ($q->get()->getResultArray() as $row) {
            if (self::normalize((string) $row['email']) === $want) {
                return $row;
            }
        }

        return null;
    }

    /**
     * The `sso_required_roles` policy (none | agents | all): true when this
     * account must not get in on a plain local password — at the login form
     * or by a remember-me cookie minted from one. Administrators are always
     * exempt, so a broken identity provider can never lock every admin out.
     */
    public static function localPasswordBlocked(array $user): bool
    {
        if (($user['role'] ?? '') === Role::Administrator->value) {
            return false;
        }
        $policy = Settings::get('sso_required_roles', 'none');
        if ($policy === 'all') {
            return true;
        }

        return $policy === 'agents' && in_array($user['role'] ?? '', [Role::Supervisor->value, Role::Agent->value], true);
    }

    /**
     * Sign this account out on every device: bump users.session_epoch (live
     * sessions end on their next request, see App\Filters\SessionEpoch) and
     * forget remembered devices. For changes made *to* someone's account by
     * someone else (deactivation, an admin 2FA reset). A person changing their
     * own credentials keeps the current session instead; see AccountController.
     */
    public static function signOutEverywhere(int $userId): void
    {
        db_connect()->table('users')->where('id', $userId)
            ->set('session_epoch', 'session_epoch + 1', false)
            ->set(['remember_selector' => null, 'remember_validator' => null, 'remember_expires' => null])
            ->update();
    }

    /**
     * True when any account collides with this address under the column
     * collation (look-alikes included). $exceptId leaves one account out, for
     * "may this account change its address to that?".
     */
    public static function emailTaken(string $email, ?int $exceptId = null): bool
    {
        $q = db_connect()->table('users')->where('email', self::normalize($email));
        if ($exceptId !== null) {
            $q->where('id !=', $exceptId);
        }

        return $q->countAllResults() > 0;
    }

    /**
     * Find or create the local account for someone an identity provider or the
     * directory has just vouched for, and apply the provider's role mapping.
     * The one place these rules live for Entra ID, OpenID Connect, SAML and LDAP:
     *
     * - Matching: the provider's stable id first (an email can be renamed at
     *   the provider), then the exact email (byEmail, never the folding column
     *   collation). A look-alike of an existing address is a conflict: never
     *   linked, never duplicated.
     * - Binding: the stable id is stored on first sign-in; a later sign-in
     *   with the same email but another id is refused, so an identity that
     *   merely claims an address cannot take over whoever owns it.
     * - An Administrator account is never linked by email to a provider it is
     *   not already linked to: a local admin is the break-glass account, and a
     *   misconfigured provider must not be a way into it.
     * - $emailVerified=false (the provider did not confirm the address) never
     *   links an existing account and never creates one.
     * - New accounts: a sealed random password, the mapped role (Requester
     *   when there is none), and staff join the default team.
     * - LDAP only, deliberately: the directory takes over the password (see
     *   linkDirectory()), and $profile (name, title, phone, department) is
     *   refreshed from it on every sign-in.
     * - Role mapping: see mappedRoleChange().
     *
     * Whether the account is active is left to the caller, which refuses
     * deactivated accounts with the same message for every provider.
     *
     * @param 'azure'|'ldap'|'oidc'|'saml' $provider
     * @param string                       $subject  the provider's stable id ('' when it sent none; LDAP: '')
     * @param array<string, string>        $profile  directory fields to keep in sync (LDAP)
     * @param array|null                   $account  the account the caller already resolved (LDAP: by the login typed)
     *
     * @return array{user: ?array, refused: ?string, error: string} the fresh row, or why not
     *                                                              (error: the validation message for REFUSED_INVALID)
     */
    public static function provision(
        string $provider,
        string $email,
        string $name,
        string $subject = '',
        ?string $mappedRole = null,
        bool $emailVerified = true,
        bool $mayCreate = true,
        array $profile = [],
        ?array $account = null,
    ): array {
        $email  = self::normalize($email);
        $column = self::SUBJECT_COLUMN[$provider] ?? null;
        $audit  = self::AUDIT_PREFIX[$provider] ?? $provider;
        $model  = new UserModel();
        $user   = $account;
        $update = [];

        if ($user === null && $column !== null && $subject !== '') {
            $user = self::bySubject($column, $subject);
        }
        if ($user === null) {
            $user = self::byEmail($email);
            if ($user === null && self::emailTaken($email)) {
                return self::refused(self::REFUSED_CONFLICT);
            }
            if ($user !== null) {
                $bound = $column !== null ? (string) ($user[$column] ?? '') : '';
                if ($bound !== '' && ! hash_equals($bound, $subject)) {
                    log_message('warning', '{p}: {email} is bound to another identity; refusing sign-in.', ['p' => self::LOG_LABEL[$provider] ?? $provider, 'email' => $email]);
                    Audit::log($audit . '.rebind_refused', $email, (int) $user['id']);

                    return self::refused(self::REFUSED_REBIND);
                }
                // Linked already: bound to this id, or (LDAP) owned by the directory.
                $linked = $column !== null ? $bound !== '' : ($user['auth_provider'] ?? null) === 'ldap';
                if (! $linked && ($user['role'] ?? '') === Role::Administrator->value && ($user['auth_provider'] ?? null) !== $provider) {
                    Audit::log($audit . '.admin_link_refused', $email, (int) $user['id']);

                    return self::refused(self::REFUSED_ADMIN_LINK);
                }
                if ($bound === '' && ! $emailVerified) {
                    return self::refused(self::REFUSED_UNVERIFIED_LINK);
                }
                if ($column !== null && $bound === '' && $subject !== '') {
                    $update[$column] = $subject;
                    Audit::log($audit . '.linked', $email, (int) $user['id']);
                }
            }
        }

        if ($user === null) {
            // An unconfirmed email never creates an account: on a provider with
            // self-registration, someone could otherwise claim victim@yourco
            // before the real person exists here, then receive their
            // email-to-ticket replies.
            if (! $emailVerified) {
                Audit::log($audit . '.provision_unverified', $email);

                return self::refused(self::REFUSED_UNVERIFIED_CREATE);
            }
            if (! $mayCreate) {
                Audit::log($audit . '.provision_disabled', $email);

                return self::refused(self::REFUSED_CREATE_OFF);
            }
            $role = $mappedRole ?? Role::Requester->value;
            $row  = UserModel::fit(array_merge([
                'name'          => $name !== '' ? $name : $email,
                'email'         => $email,
                'password_hash' => self::sealedPassword(),
                'role'          => $role,
                'title'         => $role === Role::Requester->value ? 'Employee' : 'Support Analyst',
                'group_id'      => $role === Role::Requester->value ? null : Groups::defaultId(),
                'color'         => self::randomColor(),
                'active'        => 1,
                'auth_provider' => $provider,
            ], $profile));
            if ($column !== null && $subject !== '') {
                $row[$column] = $subject;
            }
            $id = $model->insert($row);
            if ($id === false) {
                return self::invalid($provider, $email, $model->firstError());
            }
            Audit::log($audit . '.provisioned', $email . ' as ' . $role, (int) $id);

            return ['user' => $model->find($id), 'refused' => null, 'error' => ''];
        }

        if ($provider === 'ldap') {
            $update += $profile + self::linkDirectory($user);
        }
        $update += self::mappedRoleChange($user, $mappedRole, $provider);
        if ($update !== []) {
            if (! $model->update((int) $user['id'], UserModel::fit($update))) {
                return self::invalid($provider, $email, $model->firstError());
            }
            $user = $model->find((int) $user['id']);
        }

        return ['user' => $user, 'refused' => null, 'error' => ''];
    }

    /**
     * The role change a provider's group/claim mapping asks for, as columns to
     * write (empty when there is none), audited as "<provider>.role_mapped".
     * The provider is the source of truth once mapping is configured, except:
     * - Supervisor has no provider equivalent and is only ever set by hand, so
     *   a mapping that says Agent keeps the manual promotion;
     * - the last active Administrator is never demoted (that would lock
     *   everyone out of the admin area).
     * Staff without a team join the default team.
     *
     * @param array|null $user the account; null or an unchanged role gives []
     *
     * @return array<string, mixed>
     */
    public static function mappedRoleChange(?array $user, ?string $mappedRole, string $provider): array
    {
        if ($user === null || $mappedRole === null || $mappedRole === $user['role']) {
            return [];
        }
        if ($user['role'] === Role::Supervisor->value && $mappedRole === Role::Agent->value) {
            return [];
        }
        if ($user['role'] === Role::Administrator->value
            && db_connect()->table('users')->where('role', Role::Administrator->value)->where('active', 1)->countAllResults() <= 1) {
            log_message('warning', '{src}: refusing to demote the last active Administrator ({email}) via group mapping.', ['src' => self::LOG_LABEL[$provider] ?? $provider, 'email' => $user['email']]);

            return [];
        }
        $update = ['role' => $mappedRole];
        if ($mappedRole !== Role::Requester->value && empty($user['group_id'])) {
            $update['group_id'] = Groups::defaultId();
        }
        Audit::log((self::AUDIT_PREFIX[$provider] ?? $provider) . '.role_mapped', $user['email'] . ' ' . $user['role'] . ' → ' . $mappedRole, (int) $user['id']);

        return $update;
    }

    /**
     * A random password nobody knows: the account signs in through its provider.
     */
    public static function sealedPassword(): string
    {
        return password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
    }

    /**
     * One of the avatar colours, at random.
     */
    public static function randomColor(): string
    {
        return ['brand', 'ink', 'violet', 'signal'][random_int(0, 3)];
    }

    /**
     * The account bound to this provider id, compared exactly (the column's
     * collation would also match ids differing only in case or accents).
     */
    private static function bySubject(string $column, string $subject): ?array
    {
        foreach (db_connect()->table('users')->where($column, $subject)->get()->getResultArray() as $row) {
            if (hash_equals((string) $row[$column], $subject)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * A local account the directory now takes over (LDAP only). From then on
     * the directory decides: the old local password must not quietly start
     * working again if LDAP is ever switched off, when whoever was disabled in
     * the directory would get back in with it; reset links still in an inbox
     * go too.
     *
     * @return array<string, mixed> columns to write
     */
    private static function linkDirectory(array $user): array
    {
        if (($user['auth_provider'] ?? 'local') === 'ldap') {
            return ['auth_provider' => 'ldap'];
        }
        db_connect()->table('password_resets')->where('email', $user['email'])->delete();
        Audit::log('ldap.linked', $user['email'], (int) $user['id']);

        return ['auth_provider' => 'ldap', 'password_hash' => self::sealedPassword(), 'must_change_password' => 0];
    }

    /**
     * @return array{user: null, refused: string, error: string}
     */
    private static function refused(string $reason, string $error = ''): array
    {
        return ['user' => null, 'refused' => $reason, 'error' => $error];
    }

    /**
     * @return array{user: null, refused: string, error: string}
     */
    private static function invalid(string $provider, string $email, string $error): array
    {
        log_message('error', '{p}: the account for {email} could not be saved: {err}', ['p' => self::LOG_LABEL[$provider] ?? $provider, 'email' => $email, 'err' => $error]);

        return self::refused(self::REFUSED_INVALID, $error);
    }
}
