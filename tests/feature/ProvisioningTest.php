<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\Groups;
use App\Libraries\Users;
use Tests\Support\FeatureTestCase;

/**
 * Users::provision(), the one place accounts are matched to or created for
 * an identity from Entra ID, OpenID Connect, SAML or LDAP. The SSO callbacks
 * are covered end to end in SsoCallbackTest; LDAP has no test server, so its
 * rules are exercised here directly, with the ones every provider shares.
 *
 * Fixtures: Maya id 1 is the only active Administrator (local), Devin id 2
 * Agent, Priya id 3, Jordan id 7 Requester.
 *
 * @internal
 */
final class ProvisioningTest extends FeatureTestCase
{
    private function user(int $id): array
    {
        return $this->db->table('users')->where('id', $id)->get()->getRowArray();
    }

    private function audits(string $action): int
    {
        return $this->db->table('audit_log')->where('action', $action)->countAllResults();
    }

    public function testLdapCreatesAnAccountFromTheDirectoryEntry(): void
    {
        $r = Users::provision('ldap', 'Sam.Field@TicketHub.co', 'Sam Field', mappedRole: 'Agent', profile: ['name' => 'Sam Field', 'title' => 'Field Engineer', 'dept' => 'IT']);

        $this->assertNull($r['refused']);
        $u = $r['user'];
        $this->assertSame('sam.field@tickethub.co', $u['email'], 'stored lower-cased, like every other provider');
        $this->assertSame('Agent', $u['role']);
        $this->assertSame('Field Engineer', $u['title'], 'the directory title wins over the default');
        $this->assertSame('ldap', $u['auth_provider']);
        $this->assertSame(Groups::defaultId(), (int) $u['group_id']);
        $this->assertNotEmpty($u['created_at']);
        $this->assertSame(1, $this->audits('ldap.provisioned'));
    }

    public function testLdapLinkingALocalAccountHandsThePasswordToTheDirectory(): void
    {
        $this->db->table('users')->where('id', 7)->update(['must_change_password' => 1]);
        $oldHash = $this->user(7)['password_hash'];
        $this->db->table('password_resets')->insert(['email' => 'jordan.whitfield@tickethub.co', 'token_hash' => str_repeat('a', 64), 'expires_at' => date('Y-m-d H:i:s', time() + 600), 'created_at' => date('Y-m-d H:i:s')]);

        $r = Users::provision('ldap', 'jordan.whitfield@tickethub.co', 'Jordan W.', profile: ['phone' => '+1 555 0101']);

        $u = $r['user'];
        $this->assertSame(7, (int) $u['id']);
        $this->assertSame('ldap', $u['auth_provider']);
        $this->assertNotSame($oldHash, $u['password_hash'], 'the old local password stops working');
        $this->assertSame(0, (int) $u['must_change_password']);
        $this->assertSame('+1 555 0101', $u['phone'], 'directory profile is refreshed');
        $this->assertSame(0, $this->db->table('password_resets')->where('email', 'jordan.whitfield@tickethub.co')->countAllResults());
        $this->assertSame(1, $this->audits('ldap.linked'));
    }

    public function testLdapNeverConvertsALocalAdministrator(): void
    {
        $before = $this->user(1);

        $r = Users::provision('ldap', 'maya.ortiz@tickethub.co', 'Maya');

        $this->assertSame(Users::REFUSED_ADMIN_LINK, $r['refused']);
        $this->assertSame($before, $this->user(1), 'the account is left exactly as it was');
        $this->assertSame(1, $this->audits('ldap.admin_link_refused'));
    }

    public function testCreationSwitchedOffIsRefusedAndAudited(): void
    {
        $r = Users::provision('ldap', 'new.person@tickethub.co', 'New Person', mayCreate: false);

        $this->assertSame(Users::REFUSED_CREATE_OFF, $r['refused']);
        $this->assertSame(0, $this->db->table('users')->where('email', 'new.person@tickethub.co')->countAllResults());
        $this->assertSame(1, $this->audits('ldap.provision_disabled'));
    }

    public function testALookAlikeAddressIsAConflict(): void
    {
        $r = Users::provision('saml', 'jordan.whitfield@tickethüb.co', 'Jordan', subject: 'saml|idp|jordan');

        $this->assertSame(Users::REFUSED_CONFLICT, $r['refused']);
        $this->assertNull($this->user(7)['sso_subject']);
    }

    public function testMappingKeepsASupervisorAndNeverDemotesTheLastAdministrator(): void
    {
        $this->db->table('users')->where('id', 2)->update(['role' => 'Supervisor', 'auth_provider' => 'ldap']);
        Users::provision('ldap', 'devin.park@tickethub.co', 'Devin', mappedRole: 'Agent', account: $this->user(2));
        $this->assertSame('Supervisor', $this->user(2)['role']);

        $this->db->table('users')->where('id', 1)->update(['auth_provider' => 'ldap']);
        Users::provision('ldap', 'maya.ortiz@tickethub.co', 'Maya', mappedRole: 'Requester', account: $this->user(1));
        $this->assertSame('Administrator', $this->user(1)['role']);

        $this->assertSame(0, $this->audits('ldap.role_mapped'));
    }

    public function testMappingPromotesIntoTheDefaultTeam(): void
    {
        $this->db->table('users')->where('id', 7)->update(['auth_provider' => 'ldap', 'group_id' => null]);

        $r = Users::provision('ldap', 'jordan.whitfield@tickethub.co', 'Jordan', mappedRole: 'Agent', account: $this->user(7));

        $this->assertSame('Agent', $r['user']['role']);
        $this->assertSame(Groups::defaultId(), (int) $r['user']['group_id']);
        $this->assertSame(1, $this->audits('ldap.role_mapped'));
    }

    public function testAnAddressTooLongForTheColumnIsRefusedNotCut(): void
    {
        $email = 'casey@' . str_repeat(str_repeat('d', 60) . '.', 3) . 'example.com';

        $r = Users::provision('oidc', $email, 'Long', subject: 'oidc|x|long');

        $this->assertSame(Users::REFUSED_INVALID, $r['refused']);
        $this->assertNotSame('', $r['error']);
        $this->assertSame(0, $this->db->table('users')->like('email', 'casey@dddddd', 'after')->countAllResults());
    }
}
