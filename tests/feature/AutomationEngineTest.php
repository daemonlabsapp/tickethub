<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\AutomationEngine;
use App\Libraries\Mailer;
use App\Libraries\TicketIntake;
use Tests\Support\FeatureTestCase;

/**
 * Structured automations (App\Libraries\AutomationEngine).
 *
 * Event rules ("Ticket is created" / "Ticket is updated") run inline when a
 * ticket is raised or changed; "Time is reached" rules run from the cron
 * pass (run()) and fire at most once per (rule, ticket). Every firing leaves
 * a system note, an automation_log row and bumps automations.runs.
 *
 * Every seeded rule is switched off in setUp so each test sees only the
 * rules it creates. Fixtures (TicketHubSeeder): Jordan id 7 and Camille id 8
 * Requesters; Priya id 3 Agent; Luis id 6 inactive Supervisor; group 2
 * (Network & Infra) works a 24×7 calendar; group 3 is Endpoint Engineering.
 *
 * The approval guard for agents and the portal lives in WorkflowGuardsTest;
 * the automation side of it is covered here.
 *
 * @internal
 */
final class AutomationEngineTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('automations')->where('active', 1)->update(['active' => 0]);
    }

    // ------------------------------------------------------------ helpers

    private function rule(string $name, string $when, array $conditions, array $actions, int $active = 1): int
    {
        $this->db->table('automations')->insert([
            'name'    => $name, 'when_event' => $when, 'conditions' => json_encode($conditions),
            'actions' => json_encode($actions), 'runs' => 0, 'active' => $active,
        ]);

        return (int) $this->db->insertID();
    }

    private static function cond(string $field, string $op, string $value): array
    {
        return ['field' => $field, 'op' => $op, 'value' => $value];
    }

    private static function act(string $type, string $value = ''): array
    {
        return ['type' => $type, 'value' => $value];
    }

    /**
     * Raise a ticket through the one intake path, so "Ticket is created" rules run.
     */
    private function raise(string $subject, array $over = []): array
    {
        $t = (new TicketIntake(1))->create($over + [
            'subject'  => $subject, 'body' => 'Raised by AutomationEngineTest.', 'requester_id' => 7,
            'group_id' => 1, 'priority' => 'Low', 'type' => 'Incident', 'category' => 'Hardware', 'source' => 'Phone',
        ]);

        return $this->ticket($t['code']);
    }

    private function ticket(string $code): array
    {
        $t = $this->db->table('tickets')->where('code', $code)->get()->getRowArray();
        $this->assertNotNull($t, 'Ticket ' . $code . ' missing');

        return $t;
    }

    private function tags(string $code): array
    {
        return json_decode($this->ticket($code)['tags'] ?? '[]', true) ?: [];
    }

    private function logFor(int $ruleId, ?string $code = null): array
    {
        $q = $this->db->table('automation_log')->where('rule_id', $ruleId);
        if ($code !== null) {
            $q->where('ticket_code', $code);
        }

        return $q->orderBy('id')->get()->getResultArray();
    }

    private function runs(int $ruleId): int
    {
        return (int) $this->db->table('automations')->where('id', $ruleId)->get()->getRow()->runs;
    }

    private function setTicket(string $code, array $values): void
    {
        $this->db->table('tickets')->where('code', $code)->update($values);
    }

    private static function ago(float $hours): string
    {
        return date('Y-m-d H:i:s', time() - (int) round($hours * 3600));
    }

    private static function ahead(float $hours): string
    {
        return date('Y-m-d H:i:s', time() + (int) round($hours * 3600));
    }

    // ------------------------------------------------------- event rules

    public function testCreatedRuleSetsPriorityMovesGroupAndTags(): void
    {
        $rule = $this->rule('Printer triage', 'Ticket is created', [self::cond('subject', 'contains', 'PRINTER')], [
            self::act('set_priority', 'High'), self::act('move_group', '3'), self::act('add_tag', ' Floor  Two '),
        ]);

        $t = $this->raise('Office printer is jammed again');

        $this->assertSame('High', $t['priority']);
        $this->assertSame(3, (int) $t['group_id']);
        $this->assertSame(['floor-two'], $this->tags($t['code']));

        $summary = 'priority → High, moved to Endpoint Engineering, tagged "floor-two"';
        $this->assertSame(1, $this->db->table('ticket_messages')->where('ticket_id', $t['id'])->where('kind', 'system')
            ->where('body', 'Automation "Printer triage": ' . $summary)->countAllResults());

        $log = $this->logFor($rule);
        $this->assertCount(1, $log);
        $this->assertSame('automation', $log[0]['kind']);
        $this->assertSame('Printer triage', $log[0]['rule_name']);
        $this->assertSame($t['code'], $log[0]['ticket_code']);
        $this->assertSame((int) $t['id'], (int) $log[0]['ticket_id']);
        $this->assertSame('Ticket is created', $log[0]['trigger_event']);
        $this->assertSame($summary, $log[0]['summary']);
        $this->assertSame(1, $this->runs($rule));
    }

    public function testEveryConditionMustMatch(): void
    {
        $rule = $this->rule('Network printers', 'Ticket is created', [
            self::cond('subject', 'contains', 'printer'), self::cond('category', 'equals', 'network'),
        ], [self::act('set_priority', 'High')]);

        $hardware = $this->raise('Printer offline', ['category' => 'Hardware']);
        $network  = $this->raise('Printer offline', ['category' => 'Network']);

        $this->assertSame('Low', $hardware['priority'], 'one condition out of two is not a match');
        $this->assertSame('High', $network['priority'], 'equals is case-insensitive');
        $this->assertCount(0, $this->logFor($rule, $hardware['code']));
        $this->assertCount(1, $this->logFor($rule, $network['code']));
        $this->assertSame(1, $this->runs($rule));
    }

    public function testRequesterEmailAndNegatedConditions(): void
    {
        $this->rule('Finance VIP', 'Ticket is created', [
            self::cond('requester_email', 'starts_with', 'JORDAN.'), self::cond('subject', 'not_contains', 'test'),
        ], [self::act('add_tag', 'finance-vip')]);

        $jordan  = $this->raise('Laptop will not boot');
        $camille = $this->raise('Laptop will not boot', ['requester_id' => 8]);
        $probe   = $this->raise('Just a TEST, ignore');

        $this->assertSame(['finance-vip'], $this->tags($jordan['code']));
        $this->assertSame([], $this->tags($camille['code']));
        $this->assertSame([], $this->tags($probe['code']));
    }

    public function testInactiveRulesAreIgnoredAndARuleWithoutConditionsMatchesEverything(): void
    {
        $off = $this->rule('Switched off', 'Ticket is created', [], [self::act('set_priority', 'Urgent')], 0);
        $all = $this->rule('Tag everything', 'Ticket is created', [], [self::act('add_tag', 'seen')]);

        $t = $this->raise('Anything at all');

        $this->assertSame('Low', $t['priority']);
        $this->assertSame(['seen'], $this->tags($t['code']));
        $this->assertCount(0, $this->logFor($off));
        $this->assertSame(0, $this->runs($off));
        $this->assertCount(1, $this->logFor($all));
    }

    public function testCreatedAndUpdatedRulesFireOnlyOnTheirOwnEvent(): void
    {
        $onCreate = $this->rule('On create', 'Ticket is created', [], [self::act('add_tag', 'on-create')]);
        $onUpdate = $this->rule('On update', 'Ticket is updated', [], [self::act('add_tag', 'on-update')]);

        $t = $this->raise('Monitor flickers');
        $this->assertSame(['on-create'], $this->tags($t['code']));

        $lines = (new AutomationEngine())->event('Ticket is updated', (int) $t['id']);

        $this->assertSame([$t['code'] . ' — "On update": tagged "on-update"'], $lines);
        $this->assertSame(['on-create', 'on-update'], $this->tags($t['code']));
        $this->assertSame(1, $this->runs($onCreate));
        $this->assertSame('Ticket is updated', $this->logFor($onUpdate)[0]['trigger_event']);
    }

    public function testLaterRulesSeeEarlierRulesChanges(): void
    {
        $this->rule('Everything is urgent', 'Ticket is created', [], [self::act('set_priority', 'Urgent')]);
        $this->rule('Tag urgent', 'Ticket is created', [self::cond('priority', 'equals', 'Urgent')], [self::act('add_tag', 'saw-urgent')]);

        $t = $this->raise('Server room is warm');

        $this->assertSame('Urgent', $t['priority']);
        $this->assertSame(['saw-urgent'], $this->tags($t['code']));
    }

    public function testAssignAgentSkipsInactiveAccountsAndNotifiesTheAssignee(): void
    {
        $inactive = $this->rule('Give to Luis', 'Ticket is created', [], [self::act('assign_agent', '6')]);
        $active   = $this->rule('Give to Priya', 'Ticket is created', [], [self::act('assign_agent', '3')]);

        $t = $this->raise('Switch port dead');

        $this->assertSame(3, (int) $t['agent_id']);
        $this->assertSame('no applicable changes', $this->logFor($inactive)[0]['summary']);
        $this->assertSame('assigned to Priya Raman', $this->logFor($active)[0]['summary']);
        $this->assertSame(1, $this->db->table('notifications')->where('user_id', 3)->where('kind', 'assigned')
            ->where('title', $t['code'] . ' assigned to you by automation "Give to Priya"')->countAllResults());
    }

    public function testWebhookActionRefusesInternalAddresses(): void
    {
        $metadata = $this->rule('Leak metadata', 'Ticket is created', [], [self::act('webhook', 'http://169.254.169.254/latest/meta-data/')]);
        $lan      = $this->rule('Poke the LAN', 'Ticket is created', [], [self::act('webhook', 'http://10.0.0.7/hook')]);

        $this->raise('Webhook guard check');

        $this->assertSame('webhook not sent (That address (loopback, link-local or cloud metadata) is not allowed.)', $this->logFor($metadata)[0]['summary']);
        $this->assertStringStartsWith('webhook not sent (That address is on a private or reserved network.', $this->logFor($lan)[0]['summary']);
    }

    /**
     * The template action reports what actually left ("NOT sent (SMTP off…)");
     * the plain email actions do too, so the cron log never claims mail that
     * went nowhere.
     */
    public function testEmailRequesterDoesNotClaimSuccessWhenMailIsOff(): void
    {
        $this->assertFalse(Mailer::configured(), 'precondition: the test database has no mail transport');
        $rule = $this->rule('Tell the requester', 'Ticket is created', [], [self::act('email_requester', 'We have it.')]);

        $this->raise('Keyboard sticky');

        $summary = $this->logFor($rule)[0]['summary'];
        $this->assertSame('email to requester NOT sent (mail off or refused)', $summary);
    }

    // -------------------------------------------------------- time rules

    public function testResolvedTicketsAreAutoClosedAfterTheConfiguredHours(): void
    {
        $this->rule('Auto-close', 'Time is reached', [
            self::cond('status', 'equals', 'Resolved'), self::cond('hours_since_resolved', 'gte', '120'),
        ], [self::act('set_status', 'Closed')]);
        $oldResolved = self::ago(121);
        $this->setTicket('INC-2093', ['resolved_at' => $oldResolved]);
        $this->setTicket('SR-4379', ['resolved_at' => self::ago(10)]);

        $lines = (new AutomationEngine())->run();

        $this->assertSame(['INC-2093 — "Auto-close": status → Closed'], $lines);
        $this->assertSame('Closed', $this->ticket('INC-2093')['status']);
        $this->assertSame($oldResolved, $this->ticket('INC-2093')['resolved_at'], 'closing keeps the resolution time');
        $this->assertSame('Resolved', $this->ticket('SR-4379')['status']);
    }

    public function testATimeRuleFiresOnlyOncePerTicket(): void
    {
        // Still true after it fires (created_at never moves), so only the
        // once-per-(rule, ticket) record stops it repeating.
        $rule = $this->rule('Old pending', 'Time is reached', [
            self::cond('status', 'equals', 'Pending'), self::cond('hours_since_created', 'gte', '100'),
        ], [self::act('add_note', 'Still waiting on {{requester.name}}')]);
        $ticket = $this->ticket('INC-2092');

        $first  = (new AutomationEngine())->run();
        $second = (new AutomationEngine())->run();

        $this->assertSame(['INC-2092 — "Old pending": note added'], $first);
        $this->assertSame([], $second);
        $this->assertSame(1, $this->db->table('automation_runs')->where('rule_id', $rule)->countAllResults());
        $this->assertCount(1, $this->logFor($rule));
        $this->assertSame('Time is reached', $this->logFor($rule)[0]['trigger_event']);
        $this->assertSame(1, $this->runs($rule));
        $this->assertSame(1, $this->db->table('ticket_messages')->where('ticket_id', $ticket['id'])->where('kind', 'note')
            ->like('body', 'Still waiting on ', 'after')->countAllResults());
    }

    public function testNudgeUsesHoursSinceTheLastUpdate(): void
    {
        $this->rule('Nudge', 'Time is reached', [
            self::cond('status', 'equals', 'Pending'), self::cond('hours_since_updated', 'gte', '72'),
        ], [self::act('add_tag', 'nudged')]);

        (new AutomationEngine())->run();

        // Pending fixtures: INC-2092 last touched ~117h ago, SR-4377 ~58h, INC-2097 ~6h.
        $this->assertSame(['hardware', 'nudged'], $this->tags('INC-2092'));
        $this->assertNotContains('nudged', $this->tags('SR-4377'));
        $this->assertNotContains('nudged', $this->tags('INC-2097'));
    }

    public function testSlaPercentRuleEscalatesOnlyTicketsPastTheThreshold(): void
    {
        $rule = $this->rule('Escalate at 80%', 'Time is reached', [self::cond('sla_pct', 'gte', '80')], [
            self::act('escalate'), self::act('add_tag', 'sla-80'),
        ]);
        // Group 2 works round the clock, so percent used is plain wall-clock time.
        $this->setTicket('INC-2098', ['escalated' => 0, 'created_at' => self::ago(9), 'res_due' => self::ahead(1), 'paused_at' => null, 'paused_seconds' => 0]);
        $this->setTicket('INC-2094', ['group_id' => 2, 'created_at' => self::ago(1), 'res_due' => self::ahead(9), 'paused_at' => null, 'paused_seconds' => 0]);

        (new AutomationEngine())->run();

        $this->assertSame(1, (int) $this->ticket('INC-2098')['escalated']);
        $this->assertContains('sla-80', $this->tags('INC-2098'));
        $this->assertSame('escalated, tagged "sla-80"', $this->logFor($rule, 'INC-2098')[0]['summary']);
        $this->assertSame(0, (int) $this->ticket('INC-2094')['escalated']);
        $this->assertNotContains('sla-80', $this->tags('INC-2094'));
    }

    public function testTimeRulesOnlyLookAtFinishedTicketsWhenTheyAskTo(): void
    {
        $this->rule('Aged', 'Time is reached', [self::cond('hours_since_created', 'gte', '1')], [self::act('add_tag', 'aged')]);
        $this->rule('Aged and closed', 'Time is reached', [
            self::cond('status', 'equals', 'Closed'), self::cond('hours_since_created', 'gte', '1'),
        ], [self::act('add_tag', 'closed-aged')]);

        (new AutomationEngine())->run();

        $this->assertContains('aged', $this->tags('INC-2098'), 'open ticket');
        $this->assertNotContains('aged', $this->tags('INC-2091'), 'closed ticket, rule does not mention closed states');
        $this->assertContains('closed-aged', $this->tags('INC-2091'));
        $this->assertNotContains('closed-aged', $this->tags('INC-2098'));
    }

    public function testInactiveTimeRuleIsIgnored(): void
    {
        $rule = $this->rule('Dormant', 'Time is reached', [], [self::act('add_tag', 'dormant')], 0);

        $this->assertSame([], (new AutomationEngine())->run());
        $this->assertSame(0, $this->db->table('automation_runs')->where('rule_id', $rule)->countAllResults());
        $this->assertNotContains('dormant', $this->tags('INC-2098'));
    }

    public function testAutomationCannotReopenARejectedRequest(): void
    {
        $sr = $this->ticket('SR-4379');
        $this->db->table('ticket_approvals')->insert([
            'ticket_id'  => (int) $sr['id'], 'required_of' => 'Manager', 'status' => 'Rejected', 'decided_by' => 1,
            'created_at' => self::ago(2), 'decided_at' => self::ago(1),
        ]);
        $this->setTicket('SR-4379', ['status' => 'Closed', 'resolved_at' => self::ago(1)]);
        $rule = $this->rule('Reopen closed', 'Time is reached', [self::cond('status', 'equals', 'Closed')], [self::act('set_status', 'Open')]);

        (new AutomationEngine())->run();

        $this->assertSame('Closed', $this->ticket('SR-4379')['status']);
        $this->assertSame('status unchanged (rejected request)', $this->logFor($rule, 'SR-4379')[0]['summary']);
        // The same rule does reopen a closed ticket that was never rejected.
        $this->assertSame('Open', $this->ticket('SR-4378')['status']);
    }

    public function testAutomationCannotFinishARequestAwaitingApproval(): void
    {
        $sr = $this->ticket('SR-4382');
        $this->db->table('ticket_approvals')->insert([
            'ticket_id' => (int) $sr['id'], 'required_of' => 'Manager', 'status' => 'Pending', 'created_at' => self::ago(1),
        ]);
        $rule = $this->rule('Resolve laptop requests', 'Time is reached', [self::cond('subject', 'starts_with', 'New laptop for incoming')], [
            self::act('set_status', 'Resolved'), self::act('set_priority', 'High'),
        ]);

        (new AutomationEngine())->run();

        $t = $this->ticket('SR-4382');
        $this->assertSame('Open', $t['status']);
        $this->assertSame('High', $t['priority'], 'the rest of the rule still applies');
        $this->assertSame('status unchanged (waiting on an approval), priority → High', $this->logFor($rule, 'SR-4382')[0]['summary']);
    }
}
