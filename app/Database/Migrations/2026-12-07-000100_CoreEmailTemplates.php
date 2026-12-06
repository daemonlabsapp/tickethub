<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The five core notification templates ("Ticket created", "Public reply
 * sent", "Status → Resolved", "Ticket assigned", "80% of SLA") were only ever
 * inserted by the demo seeder, and without a body. AddEmailAndSso,
 * ResolvedTemplateRateLinks and VotesAndTemplateActions all meant to give
 * them bodies but ran before any row existed, so a production desk (migrate +
 * tickethub:setup) had no template behind those triggers and Mailer sent
 * nothing at all.
 *
 * This inserts any core template that is missing and fills a NULL body. A
 * body an admin has saved (even an empty one) is never overwritten. It also
 * does what VotesAndTemplateActions intended: the SLA-warning rule sends the
 * editable "80% of SLA" template instead of its hard-coded copy, when the rule
 * is still exactly as AutomationEngineV2 created it.
 *
 * Everything here is a frozen copy: a migration must not change when the
 * mailer or the seeder does. What was inserted or filled is recorded in the
 * settings table so down() undoes exactly that and nothing else.
 */
class CoreEmailTemplates extends Migration
{
    private const RECORD = 'migration_core_email_templates';
    private const RULE   = 'Warn assignee at 80% of resolution SLA';

    /**
     * The rule's action as AutomationEngineV2 wrote it.
     */
    private const OLD_WARNING_BODY = "Heads up — {{ticket.id}} \"{{ticket.subject}}\" has used 80% of its resolution SLA.\n\nDue: {{ticket.due}}\n{{ticket.agent_url}}";

    /**
     * The rating block ResolvedTemplateRateLinks appends to the resolution email.
     */
    private const RATE_BLOCK = "Rate this ticket — one tap, no sign-in needed:\n{{rate_links}}\n\nOr open {{rate_url}} to pick a score.";

    /**
     * @return list<array{name: string, trigger_event: string, recipient: string, subject: string, body: string}>
     */
    private static function templates(): array
    {
        return [
            [
                'name'    => 'Ticket received', 'trigger_event' => 'Ticket created', 'recipient' => 'Requester',
                'subject' => 'We have your request — {{ticket.id}}',
                'body'    => "Hi {{requester.first}},\n\nWe have logged your request as {{ticket.id}} — \"{{ticket.subject}}\".\n\n"
                    . "The service desk aims to resolve it by {{ticket.due}}. You can follow progress or add detail any time:\n{{ticket.url}}\n\n"
                    . '— {{service.name}}',
            ],
            [
                'name'    => 'Agent replied', 'trigger_event' => 'Public reply sent', 'recipient' => 'Requester',
                'subject' => 'Update on {{ticket.id}}',
                'body'    => "Hi {{requester.first}},\n\n{{agent.name}} replied to {{ticket.id}} — \"{{ticket.subject}}\":\n\n{{message}}\n\n"
                    . "Reply or add detail here:\n{{ticket.url}}\n\n"
                    . '— {{service.name}}',
            ],
            [
                'name'    => 'Resolution confirmed', 'trigger_event' => 'Status → Resolved', 'recipient' => 'Requester',
                'subject' => '{{ticket.id}} is resolved — how did we do?',
                'body'    => "Hi {{requester.first}},\n\n{{ticket.id}} — \"{{ticket.subject}}\" has been marked resolved.\n\n"
                    . "If everything works, no action is needed. If not, replying on the ticket within five days reopens it:\n{{ticket.url}}\n\n"
                    . self::RATE_BLOCK . "\n\n"
                    . '— {{service.name}}',
            ],
            [
                'name'    => 'Assignment notice', 'trigger_event' => 'Ticket assigned', 'recipient' => 'Agent',
                'subject' => '{{ticket.id}} assigned to you',
                'body'    => "Hi {{agent.first}},\n\n{{ticket.id}} — \"{{ticket.subject}}\" ({{ticket.priority}}) is now assigned to you.\n\n"
                    . "Requester: {{requester.name}}\nResolution due: {{ticket.due}}\n\nOpen it:\n{{ticket.agent_url}}\n\n"
                    . '— {{service.name}}',
            ],
            [
                'name'    => 'SLA breach warning', 'trigger_event' => '80% of SLA', 'recipient' => 'Group',
                'subject' => 'SLA warning — {{ticket.id}}',
                'body'    => self::OLD_WARNING_BODY,
            ],
        ];
    }

    public function up()
    {
        $record = ['inserted' => [], 'filled' => [], 'rule' => null];

        foreach (self::templates() as $tpl) {
            $rows = $this->db->table('email_templates')->where('trigger_event', $tpl['trigger_event'])->get()->getResultArray();
            if (! $rows) {
                $this->db->table('email_templates')->insert($tpl + ['active' => 1]);
                $record['inserted'][] = (int) $this->db->insertID();

                continue;
            }

            foreach ($rows as $row) {
                if ($row['body'] === null) {
                    $this->db->table('email_templates')->where('id', $row['id'])->where('body', null)->update(['body' => $tpl['body']]);
                    $record['filled'][] = (int) $row['id'];
                }
            }
        }

        // Send the editable template from the SLA-warning rule, if nobody has
        // changed the rule since AutomationEngineV2 created it.
        $warn = $this->db->table('email_templates')->where('trigger_event', '80% of SLA')->orderBy('id')->get()->getRowArray();
        $rule = $this->db->table('automations')->where('name', self::RULE)->get()->getRowArray();
        if ($warn && $rule && self::isOriginalWarningAction((string) ($rule['actions'] ?? ''))) {
            $linked = json_encode([['type' => 'email_template', 'value' => (string) $warn['id']]]);
            $this->db->table('automations')->where('id', $rule['id'])->update(['actions' => $linked]);
            $record['rule'] = ['id' => (int) $rule['id'], 'actions' => $rule['actions'], 'linked' => $linked];
        }

        $this->db->table('settings')->where('skey', self::RECORD)->delete();
        $this->db->table('settings')->insert(['skey' => self::RECORD, 'svalue' => json_encode($record)]);
    }

    public function down()
    {
        $row    = $this->db->table('settings')->where('skey', self::RECORD)->get()->getRowArray();
        $record = $row ? (json_decode((string) $row['svalue'], true) ?: []) : [];
        $bodies = array_column(self::templates(), 'body');

        // Only rows still exactly as this migration left them: an admin's
        // later edit stays.
        foreach ($record['inserted'] ?? [] as $id) {
            $this->db->table('email_templates')->where('id', (int) $id)->whereIn('body', $bodies)->delete();
        }

        foreach ($record['filled'] ?? [] as $id) {
            $this->db->table('email_templates')->where('id', (int) $id)->whereIn('body', $bodies)->update(['body' => null]);
        }
        if (! empty($record['rule']['id'])) {
            $this->db->table('automations')->where('id', (int) $record['rule']['id'])
                ->where('actions', (string) ($record['rule']['linked'] ?? ''))
                ->update(['actions' => $record['rule']['actions']]);
        }
        $this->db->table('settings')->where('skey', self::RECORD)->delete();
    }

    private static function isOriginalWarningAction(string $json): bool
    {
        $actions = json_decode($json, true);

        return is_array($actions) && $actions === [['type' => 'email_agent', 'value' => self::OLD_WARNING_BODY]];
    }
}
