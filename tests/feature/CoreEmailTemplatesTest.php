<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Migrations\CoreEmailTemplates;
use Config\Database;
use Tests\Support\FeatureTestCase;

/**
 * A production install is migrate + tickethub:setup, never the demo seeder:
 * the core notification templates must come from the migrations, with bodies,
 * or Mailer::sendTemplate() has nothing to send.
 *
 * @internal
 */
final class CoreEmailTemplatesTest extends FeatureTestCase
{
    private const CORE = ['Ticket created', 'Public reply sent', 'Status → Resolved', 'Ticket assigned', '80% of SLA'];

    /**
     * These tests run migrations or drop tables themselves.
     */
    protected bool $changesSchema = true;

    /**
     * Migrated, not seeded: what a production desk starts with.
     */
    protected $seed = '';

    public function testAFreshMigrateHasEveryCoreTemplateWithABody(): void
    {
        $this->assertSame(0, $this->db->table('users')->countAllResults(), 'this test needs an unseeded database');

        foreach (self::CORE as $trigger) {
            $rows = $this->db->table('email_templates')->where('trigger_event', $trigger)->get()->getResultArray();
            $this->assertCount(1, $rows, "exactly one '{$trigger}' template");
            $this->assertSame('1', (string) $rows[0]['active'], "'{$trigger}' is active");
            $this->assertNotSame('', trim((string) $rows[0]['subject']), "'{$trigger}' has a subject");
            $this->assertNotSame('', trim((string) $rows[0]['body']), "'{$trigger}' has a body");
        }
    }

    public function testBodiesCarryThePlaceholdersTheMailerFills(): void
    {
        $body = fn (string $trigger): string => (string) $this->db->table('email_templates')->where('trigger_event', $trigger)->get()->getRow()->body;

        $this->assertStringContainsString('{{message}}', $body('Public reply sent'));
        $this->assertStringContainsString('{{rate_links}}', $body('Status → Resolved'));
        $this->assertStringContainsString('{{rate_url}}', $body('Status → Resolved'));
        $this->assertStringContainsString('{{ticket.url}}', $body('Ticket created'));
        $this->assertStringContainsString('{{ticket.agent_url}}', $body('Ticket assigned'));

        // Every placeholder used is one Mailer::vars() knows.
        $known = ['ticket.id', 'ticket.subject', 'ticket.status', 'ticket.priority', 'ticket.due', 'ticket.url', 'ticket.agent_url',
            'requester.name', 'requester.first', 'agent.name', 'agent.first', 'message', 'service.name', 'rate_url', 'rate_links'];

        foreach (self::CORE as $trigger) {
            preg_match_all('/\{\{([a-z_.]+)\}\}/', $body($trigger), $m);
            $this->assertSame([], array_values(array_diff($m[1], $known)), "'{$trigger}' uses an unknown placeholder");
        }
    }

    public function testTheSlaWarningRuleSendsTheEditableTemplate(): void
    {
        $tpl  = $this->db->table('email_templates')->where('trigger_event', '80% of SLA')->get()->getRow();
        $rule = $this->db->table('automations')->where('name', 'Warn assignee at 80% of resolution SLA')->get()->getRow();

        $this->assertSame([['type' => 'email_template', 'value' => (string) $tpl->id]], json_decode($rule->actions, true));
    }

    public function testRerunningFillsMissingBodiesButKeepsAnAdminsEdits(): void
    {
        $this->db->table('email_templates')->where('trigger_event', 'Ticket created')->update(['body' => null]);
        $this->db->table('email_templates')->where('trigger_event', 'Ticket assigned')->update(['body' => 'Our own words']);
        $this->db->table('email_templates')->where('trigger_event', 'Public reply sent')->update(['body' => '']);
        $this->db->table('email_templates')->where('trigger_event', '80% of SLA')->delete();

        (new CoreEmailTemplates(Database::forge($this->DBGroup)))->up();

        $body = fn (string $trigger) => $this->db->table('email_templates')->where('trigger_event', $trigger)->get()->getRow()->body;
        $this->assertStringContainsString('{{ticket.url}}', (string) $body('Ticket created'));
        $this->assertSame('Our own words', $body('Ticket assigned'));
        $this->assertSame('', $body('Public reply sent'), 'an emptied body is an admin decision too');
        $this->assertNotEmpty($body('80% of SLA'), 'a deleted core template comes back');

        foreach (self::CORE as $trigger) {
            $this->assertSame(1, $this->db->table('email_templates')->where('trigger_event', $trigger)->countAllResults(), "no duplicate '{$trigger}'");
        }
    }

    public function testDownRemovesOnlyWhatItAdded(): void
    {
        $migration = new CoreEmailTemplates(Database::forge($this->DBGroup));
        $this->db->table('email_templates')->where('trigger_event', 'Ticket assigned')->update(['body' => 'Edited since']);

        $migration->down();

        $this->assertSame(0, $this->db->table('email_templates')->where('trigger_event', 'Ticket created')->countAllResults());
        $this->assertSame(1, $this->db->table('email_templates')->where('trigger_event', 'Ticket assigned')->countAllResults(), 'an edited template is kept');
        $this->assertSame(1, $this->db->table('email_templates')->where('trigger_event', 'Request approved')->countAllResults(), 'other templates are untouched');

        $migration->up();
        $this->assertSame(1, $this->db->table('email_templates')->where('trigger_event', 'Ticket created')->countAllResults());
    }
}
