<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Role;
use CodeIgniter\Model;

/**
 * Accounts (the users table), written with validation.
 *
 * Every create and every profile, role or organization change goes through
 * here: Admin → Agents and People, the CSV import, the JSON API, the setup
 * command and single sign-on / directory provisioning (App\Libraries\Users).
 * Credential changes (password, two-factor, remembered devices, session
 * epoch) keep their own narrow writes in the code that owns them.
 *
 * What validation does not decide is whether an email is free: that needs the
 * exact-match and look-alike rules of App\Libraries\Users (byEmail /
 * emailTaken), so callers check it first; the unique index on users.email is
 * the backstop.
 */
class UserModel extends Model
{
    public const ROLES = [Role::Administrator->value, Role::Supervisor->value, Role::Agent->value, Role::Requester->value];

    /**
     * Values of users.auth_provider: how the account last signed in.
     */
    public const PROVIDERS = ['local', 'ldap', 'azure', 'oidc', 'saml'];

    /**
     * Column widths of the free-text profile fields (see fit()).
     */
    public const WIDTHS = ['name' => 100, 'title' => 100, 'dept' => 60, 'site' => 60, 'phone' => 40];

    protected $table            = 'users';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps    = true;
    protected $dateFormat       = 'datetime';
    protected $createdField     = 'created_at';
    protected $updatedField     = 'updated_at';
    protected $allowedFields    = [
        'name', 'email', 'password_hash', 'role', 'title', 'group_id', 'dept', 'site', 'phone', 'color',
        'active', 'must_change_password', 'org_id', 'auth_provider', 'azure_oid', 'sso_subject',
    ];
    protected $validationRules = [
        'name'                 => ['label' => 'Validation.field.name', 'rules' => 'required|max_length[100]'],
        'email'                => ['label' => 'Validation.field.email', 'rules' => 'required|max_length[150]|valid_email'],
        'password_hash'        => ['label' => 'Validation.field.password', 'rules' => 'required'],
        'role'                 => ['label' => 'Validation.field.role', 'rules' => 'required|in_list[Administrator,Supervisor,Agent,Requester]'],
        'title'                => ['label' => 'Validation.field.title', 'rules' => 'permit_empty|max_length[100]'],
        'dept'                 => ['label' => 'Validation.field.dept', 'rules' => 'permit_empty|max_length[60]'],
        'site'                 => ['label' => 'Validation.field.site', 'rules' => 'permit_empty|max_length[60]'],
        'phone'                => ['label' => 'Validation.field.phone', 'rules' => 'permit_empty|max_length[40]'],
        'color'                => ['label' => 'Validation.field.color', 'rules' => 'permit_empty|max_length[10]'],
        'group_id'             => ['label' => 'Validation.field.group', 'rules' => 'permit_empty|is_natural_no_zero'],
        'org_id'               => ['label' => 'Validation.field.org', 'rules' => 'permit_empty|is_natural_no_zero'],
        'active'               => ['label' => 'Validation.field.active', 'rules' => 'permit_empty|in_list[0,1]'],
        'must_change_password' => ['label' => 'Validation.field.mustChange', 'rules' => 'permit_empty|in_list[0,1]'],
        'auth_provider'        => ['label' => 'Validation.field.provider', 'rules' => 'permit_empty|in_list[local,ldap,azure,oidc,saml]'],
        'azure_oid'            => ['label' => 'Validation.field.azureOid', 'rules' => 'permit_empty|max_length[64]'],
        'sso_subject'          => ['label' => 'Validation.field.ssoSubject', 'rules' => 'permit_empty|max_length[255]'],
    ];
    protected $validationMessages = [
        'name'                 => ['required' => 'Validation.model.required', 'max_length' => 'Validation.model.tooLong'],
        'email'                => ['required' => 'Validation.model.required', 'max_length' => 'Validation.model.tooLong', 'valid_email' => 'Admin.msg.users.invalidEmail'],
        'password_hash'        => ['required' => 'Validation.model.required'],
        'role'                 => ['required' => 'Validation.model.required', 'in_list' => 'Validation.model.oneOf'],
        'title'                => ['max_length' => 'Validation.model.tooLong'],
        'dept'                 => ['max_length' => 'Validation.model.tooLong'],
        'site'                 => ['max_length' => 'Validation.model.tooLong'],
        'phone'                => ['max_length' => 'Validation.model.tooLong'],
        'color'                => ['max_length' => 'Validation.model.tooLong'],
        'group_id'             => ['is_natural_no_zero' => 'Validation.model.id'],
        'org_id'               => ['is_natural_no_zero' => 'Validation.model.id'],
        'active'               => ['in_list' => 'Validation.model.flag'],
        'must_change_password' => ['in_list' => 'Validation.model.flag'],
        'auth_provider'        => ['in_list' => 'Validation.model.oneOf'],
        'azure_oid'            => ['max_length' => 'Validation.model.tooLong'],
        'sso_subject'          => ['max_length' => 'Validation.model.tooLong'],
    ];

    /**
     * Cut the free-text profile fields to their column widths. Before strict
     * SQL mode the database did this silently; doing it here keeps accepting
     * what was accepted (a long display name from a form, a directory or an
     * identity provider) while validation guards everything else. Email is
     * never cut: a shortened address is a different address.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function fit(array $row): array
    {
        foreach (self::WIDTHS as $col => $width) {
            if (isset($row[$col]) && is_string($row[$col])) {
                $row[$col] = mb_substr($row[$col], 0, $width);
            }
        }

        return $row;
    }

    /**
     * The first validation error of the last insert/update, for a toast or an API answer.
     */
    public function firstError(): string
    {
        $errors = $this->errors();

        return $errors === [] ? '' : (string) reset($errors);
    }
}
