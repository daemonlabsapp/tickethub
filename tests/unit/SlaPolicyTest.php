<?php

use App\Libraries\SlaPolicy;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Choosing the SLA policy for a ticket's priority: explicit slas.priority
 * first, the old "priority word in the name" rule only as a fallback.
 *
 * @internal
 */
final class SlaPolicyTest extends CIUnitTestCase
{
    public function testExplicitPriorityAppliesWhateverTheName(): void
    {
        $policies = [
            ['id' => 1, 'name' => 'Bronze', 'priority' => 'Low'],
            ['id' => 2, 'name' => 'Gold', 'priority' => 'Urgent'],
        ];

        $this->assertSame(2, SlaPolicy::pick($policies, 'Urgent')['id']);
        $this->assertSame(1, SlaPolicy::pick($policies, 'Low')['id']);
        $this->assertNull(SlaPolicy::pick($policies, 'High'));
    }

    public function testExplicitPriorityBeatsANameMatch(): void
    {
        $policies = [
            ['id' => 1, 'name' => 'Priority 2 — High', 'priority' => null],
            ['id' => 2, 'name' => 'Silver', 'priority' => 'High'],
        ];

        $this->assertSame(2, SlaPolicy::pick($policies, 'High')['id']);
    }

    public function testNameFallbackForPoliciesWithoutAPriority(): void
    {
        $policies = [
            ['id' => 1, 'name' => 'Slow lane'],                              // no column yet: name only
            ['id' => 2, 'name' => 'Priority 4 — low', 'priority' => ''],
            ['id' => 3, 'name' => 'Medium (tagged High)', 'priority' => 'High'], // has a priority: never a name match
        ];

        $this->assertSame(2, SlaPolicy::pick($policies, 'Low')['id']);
        $this->assertNull(SlaPolicy::pick($policies, 'Medium'));
        $this->assertNull(SlaPolicy::pick($policies, ''));
    }

    public function testBackfillNeedsExactlyOnePriorityWord(): void
    {
        $this->assertSame('Urgent', SlaPolicy::priorityFromName('Priority 1 — Urgent'));
        $this->assertSame('Medium', SlaPolicy::priorityFromName('medium tickets'));
        $this->assertNull(SlaPolicy::priorityFromName('Gold'));
        $this->assertNull(SlaPolicy::priorityFromName('High and Urgent'));
        $this->assertNull(SlaPolicy::priorityFromName('Slow lane'));
    }
}
