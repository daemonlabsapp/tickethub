<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\Settings;
use Tests\Support\FeatureTestCase;

/**
 * Admin changes leave an audit row, including the ones that used to slip
 * through (adding a team, an SLA or a field, deleting a field, editing an
 * email template).
 *
 * Fixtures (TicketHubSeeder): Maya id 1 Administrator.
 *
 * @internal
 */
final class AdminAuditTrailTest extends FeatureTestCase
{
    private function assertAudited(string $action, string $detail): void
    {
        $row = $this->db->table('audit_log')->where('action', $action)->orderBy('id', 'DESC')->get(1)->getRowArray();
        $this->assertNotNull($row, 'no audit row for ' . $action);
        $this->assertSame($detail, $row['detail']);
        $this->assertSame(1, (int) $row['user_id']);
    }

    public function testAddingATeamIsAudited(): void
    {
        $this->postForm('app/admin/groups', ['name' => 'Facilities'], $this->sessionFor(1))->assertRedirect();
        $this->assertAudited('admin.group_added', 'Facilities');
    }

    public function testAddingAnSlaIsAudited(): void
    {
        $this->postForm('app/admin/slas', ['name' => 'Gold'], $this->sessionFor(1))->assertRedirect();
        $this->assertAudited('admin.sla_added', 'Gold');
    }

    public function testAddingChangingAndDeletingAFieldAreAudited(): void
    {
        $this->postForm('app/admin/fields', ['label' => 'Asset tag', 'type' => 'Text'], $this->sessionFor(1))->assertRedirect();
        $this->assertAudited('admin.field_added', 'Asset tag');

        $id = (int) $this->db->table('ticket_fields')->where('label', 'Asset tag')->get()->getRow()->id;
        $this->postForm('app/admin/fields/' . $id, ['label' => 'Asset number', 'type' => 'Text'], $this->sessionFor(1))->assertRedirect();
        $this->assertAudited('admin.field_updated', 'Asset number');

        $this->postForm('app/admin/fields/' . $id . '/delete', [], $this->sessionFor(1))->assertRedirect();
        $this->assertAudited('admin.field_deleted', 'Asset number');
        $this->assertSame(0, $this->db->table('ticket_fields')->where('id', $id)->countAllResults());
    }

    public function testEditingAnEmailTemplateIsAudited(): void
    {
        $tpl = $this->db->table('email_templates')->orderBy('id')->get(1)->getRowArray();
        $this->assertNotNull($tpl);

        $this->postForm('app/admin/templates/' . $tpl['id'], ['subject' => 'New subject', 'body' => 'Body'], $this->sessionFor(1))->assertRedirect();
        $this->assertAudited('admin.template_updated', $tpl['name']);
    }

    public function testTheLogRetentionSettingIsSavedAndAudited(): void
    {
        $this->postForm('app/admin/data', ['retention_log_days' => '14'], $this->sessionFor(1))->assertRedirect();

        $this->assertSame('14', Settings::get('retention_log_days'));
        $row = $this->db->table('audit_log')->where('action', 'admin.retention_saved')->orderBy('id', 'DESC')->get(1)->getRowArray();
        $this->assertStringContainsString('logs=14d', $row['detail']);
    }
}
