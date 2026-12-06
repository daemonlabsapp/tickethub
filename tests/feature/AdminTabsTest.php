<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FeatureTestCase;

/**
 * The Admin tabs that had no HTTP test: each renders its own section for an
 * administrator, and its save actions persist (and, where the controller
 * audits them, leave an audit row). Access for other roles is covered in
 * RoleAccessTest.
 *
 * @internal
 */
final class AdminTabsTest extends FeatureTestCase
{
    private const MAYA = 1;

    private function admin(): array
    {
        return $this->sessionFor(self::MAYA);
    }

    private function saved(string $key): string
    {
        Settings::flush();

        return Settings::get($key);
    }

    #[DataProvider('provideTheTabRendersItsOwnSection')]
    public function testTheTabRendersItsOwnSection(string $tab, string $marker): void
    {
        $result = $this->withSession($this->admin())->get('app/admin/' . $tab);
        $result->assertOK();
        $body = $result->response()->getBody();

        $this->assertStringContainsString('value="' . $tab . '" selected', $body, 'the section picker shows this tab, not the fallback');
        $this->assertStringContainsString($marker, $body);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideTheTabRendersItsOwnSection(): iterable
    {
        return [
            'groups'           => ['groups', 'First line triage and support'],
            'SLA policies'     => ['sla', 'app/admin/toggle/sla/1'],
            'business hours'   => ['hours', 'name="app_timezone"'],
            'ticket fields'    => ['fields', 'Impacted site'],
            'email templates'  => ['email', 'app/admin/toggle/template/1'],
            'email settings'   => ['mail', 'name="graph_mailbox"'],
            'single sign-on'   => ['sso', 'name="azure_tenant_id"'],
            'integrations'     => ['integrations', 'name="pdq_api_key"'],
            'canned responses' => ['canned', 'Asking for more detail'],
            'ticket templates' => ['templates', 'app/admin/ticket-templates'],
            'data retention'   => ['data', 'name="retention_closed_days"'],
            'address & HTTPS'  => ['address', 'php spark tickethub:url'],
            'audit log'        => ['audit', 'Audit'],
        ];
    }

    public function testAnUnknownTabFallsBackToAgents(): void
    {
        $result = $this->withSession($this->admin())->get('app/admin/no-such-tab');
        $result->assertOK();
        $this->assertStringContainsString('value="agents" selected', $result->response()->getBody());
    }

    public function testTheAuditTabListsRecentEntries(): void
    {
        $this->db->table('audit_log')->insert(['user_id' => 1, 'action' => 'test.marker', 'detail' => 'needle-7f3a', 'created_at' => date('Y-m-d H:i:s')]);

        $result = $this->withSession($this->admin())->get('app/admin/audit');
        $this->assertStringContainsString('needle-7f3a', $result->response()->getBody());
    }

    // ------------------------------------------------------------- SLAs

    public function testAddingAnSlaPolicy(): void
    {
        $this->postForm('app/admin/slas', [
            'name' => 'VIP', 'first_response' => '10 minutes', 'resolution' => '2 hours', 'hours' => '24×7',
        ], $this->admin())->assertRedirectTo('/app/admin/sla');

        $this->seeInDatabase('slas', ['name' => 'VIP', 'first_response' => '10 minutes', 'resolution' => '2 hours', 'active' => 1]);
    }

    public function testAnSlaWithoutANameIsNotSaved(): void
    {
        $before = $this->db->table('slas')->countAllResults();
        $this->postForm('app/admin/slas', ['name' => '', 'first_response' => '1 hour'], $this->admin());
        $this->assertSame($before, $this->db->table('slas')->countAllResults());
    }

    // -------------------------------------------------- business hours

    public function testAddingBusinessHoursIsSavedAndAudited(): void
    {
        $this->postForm('app/admin/hours', [
            'name' => 'Europe office', 'tz' => 'Europe/Paris', 'days' => 'Mon-Fri', 'time_range' => '09:00 - 17:30',
        ], $this->admin())->assertRedirectTo('/app/admin/hours');

        $this->seeInDatabase('business_hours', ['name' => 'Europe office', 'tz' => 'Europe/Paris', 'time_range' => '09:00 - 17:30']);
        $this->seeInDatabase('audit_log', ['action' => 'admin.hours_added', 'detail' => 'Europe office', 'user_id' => self::MAYA]);
    }

    public function testTheSiteTimezoneIsValidatedSavedAndAudited(): void
    {
        $this->postForm('app/admin/timezone', ['app_timezone' => 'America/Vancouver'], $this->admin())->assertRedirectTo('/app/admin/hours');
        $this->assertSame('America/Vancouver', $this->saved('app_timezone'));
        $this->seeInDatabase('audit_log', ['action' => 'admin.timezone_changed', 'detail' => 'America/Vancouver']);

        $this->postForm('app/admin/timezone', ['app_timezone' => 'Mars/Olympus_Mons'], $this->admin());
        $this->assertSame('America/Vancouver', $this->saved('app_timezone'), 'an unknown zone is refused');
        $this->dontSeeInDatabase('audit_log', ['action' => 'admin.timezone_changed', 'detail' => 'Mars/Olympus_Mons']);
    }

    // ----------------------------------------------------------- groups

    public function testAddingAGroup(): void
    {
        $this->postForm('app/admin/groups', ['name' => 'Facilities', 'description' => 'Buildings and badges', 'hours_id' => 2], $this->admin())
            ->assertRedirectTo('/app/admin/groups');

        $this->seeInDatabase('groups', ['name' => 'Facilities', 'description' => 'Buildings and badges', 'hours_id' => 2]);
        $this->assertStringContainsString(
            'Buildings and badges',
            $this->withSession($this->admin())->get('app/admin/groups')->response()->getBody(),
        );
    }

    // ----------------------------------------------------- ticket fields

    public function testAddingADropdownField(): void
    {
        $this->postForm('app/admin/fields', [
            'label' => 'Building', 'type' => 'Dropdown', 'required' => 'yes', 'agents' => '1', 'portal' => '1', 'options' => "North\nSouth",
        ], $this->admin())->assertRedirectTo('/app/admin/fields');

        $f = $this->db->table('ticket_fields')->where('label', 'Building')->get()->getRowArray();
        $this->assertNotNull($f);
        $this->assertSame('Dropdown', $f['type']);
        $this->assertSame(1, (int) $f['required']);
        $this->assertSame(1, (int) $f['portal']);
    }

    // --------------------------------------------------- email templates

    public function testEditingAnEmailTemplate(): void
    {
        $tpl = $this->db->table('email_templates')->orderBy('id')->get()->getRowArray();

        $this->postForm('app/admin/templates/' . $tpl['id'], ['subject' => 'Re: {{ticket.code}} updated', 'body' => 'New body text'], $this->admin())
            ->assertRedirectTo('/app/admin/email');
        $this->seeInDatabase('email_templates', ['id' => $tpl['id'], 'subject' => 'Re: {{ticket.code}} updated', 'body' => 'New body text']);

        $this->postForm('app/admin/templates/' . $tpl['id'], ['subject' => '', 'body' => 'x'], $this->admin());
        $this->seeInDatabase('email_templates', ['id' => $tpl['id'], 'subject' => 'Re: {{ticket.code}} updated'], 'a blank subject is refused');
    }

    // ------------------------------------------------- canned responses

    public function testAddingACannedResponseIsSavedAndAudited(): void
    {
        $this->postForm('app/admin/canned', ['title' => 'Laptop ready', 'body' => 'Your laptop is ready for pickup.', 'shortcut' => '/Laptop Ready'], $this->admin())
            ->assertRedirectTo('/app/admin/canned');

        $this->seeInDatabase('canned_responses', ['title' => 'Laptop ready', 'shortcut' => 'laptop-ready', 'scope' => 'global']);
        $this->seeInDatabase('audit_log', ['action' => 'canned.created', 'detail' => 'Laptop ready']);
    }

    // -------------------------------------------------- ticket templates

    public function testAddingATicketTemplateIsSavedAndAudited(): void
    {
        $this->postForm('app/admin/ticket-templates', [
            'name' => 'New starter', 'subject' => 'Set up a new starter', 'body' => 'Accounts, laptop, badge.',
            'type' => 'Service request', 'priority' => 'High', 'group_id' => 1, 'tasks' => "Create account\n\nOrder laptop\n",
        ], $this->admin())->assertRedirectTo('/app/admin/templates');

        $t = $this->db->table('ticket_templates')->where('name', 'New starter')->get()->getRowArray();
        $this->assertNotNull($t);
        $this->assertSame('Service request', $t['type']);
        $this->assertSame(['Create account', 'Order laptop'], json_decode($t['tasks'], true));
        $this->assertSame(self::MAYA, (int) $t['created_by']);
        $this->seeInDatabase('audit_log', ['action' => 'template.created', 'detail' => 'New starter']);
    }

    // --------------------------------------------------- data retention

    public function testRetentionSettingsAreClampedSavedAndAudited(): void
    {
        $this->postForm('app/admin/data', [
            'retention_closed_days'           => '365', 'retention_purge_attachments' => '1', 'retention_audit_days' => '99999',
            'retention_webhook_delivery_days' => '-5', 'retention_notification_days' => '30',
        ], $this->admin())->assertRedirectTo('/app/admin/data');

        $this->assertSame('365', $this->saved('retention_closed_days'));
        $this->assertSame('1', $this->saved('retention_purge_attachments'));
        $this->assertSame('3650', $this->saved('retention_audit_days'), 'capped at ten years');
        $this->assertSame('0', $this->saved('retention_webhook_delivery_days'), 'negative means keep');
        $this->seeInDatabase('audit_log', ['action' => 'admin.retention_saved']);
    }

    // --------------------------------------------------- single sign-on

    public function testSsoSettingsAreSavedAndAuditedAndABlankSecretKeepsTheOldOne(): void
    {
        $form = [
            'azure_enabled'   => '1', 'azure_tenant_id' => '11111111-2222-3333-4444-555555555555',
            'azure_client_id' => ' app-client-id ', 'azure_client_secret' => 'first-secret',
        ];
        $this->postForm('app/admin/sso', $form, $this->admin())->assertRedirectTo('/app/admin/sso');

        $this->assertSame('1', $this->saved('azure_enabled'));
        $this->assertSame('app-client-id', $this->saved('azure_client_id'));
        $this->assertSame('first-secret', $this->saved('azure_client_secret'));
        $this->seeInDatabase('audit_log', ['action' => 'admin.sso_saved', 'detail' => 'enabled=1']);

        $this->postForm('app/admin/sso', ['azure_client_secret' => ''] + $form, $this->admin());
        $this->assertSame('first-secret', $this->saved('azure_client_secret'), 'the form never shows the secret, so blank means unchanged');
    }

    public function testAMultiTenantEntraEndpointIsRefused(): void
    {
        $this->postForm('app/admin/sso', ['azure_enabled' => '1', 'azure_tenant_id' => 'common', 'azure_client_id' => 'x'], $this->admin())
            ->assertRedirectTo('/app/admin/sso');

        $this->assertNotSame('common', $this->saved('azure_tenant_id'));
        $this->assertNotSame('1', $this->saved('azure_enabled'));
        $this->dontSeeInDatabase('audit_log', ['action' => 'admin.sso_saved']);
    }

    // ------------------------------------------------- inbound + graph

    public function testInboundEmailSettingsAreSavedAndTheSecretRotates(): void
    {
        $this->postForm('app/admin/inbound', [
            'inbound_email_enabled' => '1', 'inbound_unknown_policy' => 'drop', 'inbound_reopen_days' => '999', 'regenerate' => '1',
        ], $this->admin())->assertRedirectTo('/app/admin/mail');

        $this->assertSame('1', $this->saved('inbound_email_enabled'));
        $this->assertSame('drop', $this->saved('inbound_unknown_policy'));
        $this->assertSame('365', $this->saved('inbound_reopen_days'), 'capped at a year');
        $first = $this->saved('inbound_email_secret');
        $this->assertNotSame('', $first);
        $this->seeInDatabase('audit_log', ['action' => 'admin.inbound_secret_rotated']);
        $this->seeInDatabase('audit_log', ['action' => 'admin.inbound_saved', 'detail' => 'enabled=1']);

        $this->postForm('app/admin/inbound', ['inbound_email_enabled' => '1', 'regenerate' => '1'], $this->admin());
        $this->assertNotSame($first, $this->saved('inbound_email_secret'));

        $this->postForm('app/admin/inbound', ['inbound_unknown_policy' => 'anything-else'], $this->admin());
        $this->assertSame('0', $this->saved('inbound_email_enabled'));
        $this->assertSame('create', $this->saved('inbound_unknown_policy'), 'unknown values fall back to create');
    }

    public function testGraphMailboxSettingsAreSavedAndAudited(): void
    {
        $this->postForm('app/admin/graph', ['graph_inbound_enabled' => '1', 'graph_mailbox' => ' Help@TicketHub.co '], $this->admin())
            ->assertRedirectTo('/app/admin/mail');

        $this->assertSame('1', $this->saved('graph_inbound_enabled'));
        $this->assertSame('help@tickethub.co', $this->saved('graph_mailbox'));
        $this->seeInDatabase('audit_log', ['action' => 'admin.graph_saved']);
    }

    // -------------------------------------------------------------- PDQ

    public function testPdqSettingsAreSavedAndAudited(): void
    {
        $this->postForm('app/admin/pdq', ['pdq_enabled' => '1', 'pdq_api_key' => 'pdq-key-1', 'pdq_base_url' => '', 'pdq_auto_sync' => '1'], $this->admin())
            ->assertRedirectTo('/app/admin/integrations');

        $this->assertSame('1', $this->saved('pdq_enabled'));
        $this->assertSame('pdq-key-1', $this->saved('pdq_api_key'));
        $this->assertSame('https://app.pdq.com/v1/api', $this->saved('pdq_base_url'), 'blank means the default endpoint');
        $this->seeInDatabase('audit_log', ['action' => 'admin.pdq_saved', 'detail' => 'enabled=1 autosync=1']);

        $this->postForm('app/admin/pdq', ['pdq_enabled' => '1', 'pdq_api_key' => ''], $this->admin());
        $this->assertSame('pdq-key-1', $this->saved('pdq_api_key'), 'a blank key keeps the stored one');
    }

    public function testAPdqAddressOnAPrivateNetworkIsRefused(): void
    {
        $this->postForm('app/admin/pdq', ['pdq_enabled' => '1', 'pdq_api_key' => 'k', 'pdq_base_url' => 'http://10.0.0.5/api'], $this->admin())
            ->assertRedirectTo('/app/admin/integrations');

        $this->assertNotSame('1', $this->saved('pdq_enabled'));
        $this->assertNotSame('http://10.0.0.5/api', $this->saved('pdq_base_url'));
        $this->dontSeeInDatabase('audit_log', ['action' => 'admin.pdq_saved']);
    }

    // ---------------------------------------------------------- access

    public function testAnAgentCannotChangeAdminSettings(): void
    {
        $priya = $this->sessionFor(3);

        $this->postForm('app/admin/slas', ['name' => 'Sneaky SLA'], $priya)->assertRedirectTo('/app/dashboard');
        $this->postForm('app/admin/timezone', ['app_timezone' => 'Asia/Tokyo'], $priya)->assertRedirectTo('/app/dashboard');
        $this->postForm('app/admin/data', ['retention_closed_days' => '1'], $priya)->assertRedirectTo('/app/dashboard');

        $this->dontSeeInDatabase('slas', ['name' => 'Sneaky SLA']);
        $this->assertNotSame('Asia/Tokyo', $this->saved('app_timezone'));
        $this->assertNotSame('1', $this->saved('retention_closed_days'));
    }
}
