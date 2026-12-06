<?php

use App\Libraries\Approvals;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Who may decide a service-request approval.
 *
 * @internal
 */
final class ApprovalsTest extends CIUnitTestCase
{
    private const TICKET = ['requester_id' => 7];

    public function testSupervisorMayDecideSomeoneElsesRequest(): void
    {
        $this->assertNull(Approvals::decisionProblem(['id' => 6, 'role' => 'Supervisor'], self::TICKET, ['requested_by' => 7]));
        $this->assertNull(Approvals::decisionProblem(['id' => 1, 'role' => 'Administrator'], self::TICKET, ['requested_by' => null]));
        $this->assertNull(Approvals::decisionProblem(['id' => 1, 'role' => 'Administrator'], self::TICKET, []), 'rows from before the column existed');
    }

    public function testAgentsAndRequestersMayNot(): void
    {
        $this->assertNotNull(Approvals::decisionProblem(['id' => 2, 'role' => 'Agent'], self::TICKET, []));
        $this->assertNotNull(Approvals::decisionProblem(['id' => 9, 'role' => 'Requester'], self::TICKET, []));
    }

    public function testNobodyDecidesARequestForThemselves(): void
    {
        $this->assertStringContainsString('your own request', (string) Approvals::decisionProblem(['id' => 7, 'role' => 'Supervisor'], self::TICKET, []));
    }

    public function testNobodyDecidesARequestTheyRaisedOnSomeonesBehalf(): void
    {
        $this->assertStringContainsString('You raised this request', (string) Approvals::decisionProblem(['id' => 1, 'role' => 'Administrator'], self::TICKET, ['requested_by' => 1]));
        $this->assertStringContainsString('You raised this request', (string) Approvals::decisionProblem(['id' => '6', 'role' => 'Supervisor'], self::TICKET, ['requested_by' => '6']));
    }
}
