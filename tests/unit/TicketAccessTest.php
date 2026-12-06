<?php

use App\Libraries\TicketAccess;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The pure requester-visibility rule behind TicketAccess: own tickets always,
 * a colleague's only when the viewer's organization shares tickets and the
 * requester is in that same organization.
 *
 * @internal
 */
final class TicketAccessTest extends CIUnitTestCase
{
    public function testOwnTicketIsAlwaysVisible(): void
    {
        $this->assertTrue(TicketAccess::allows(7, 0, 7, null));
        $this->assertTrue(TicketAccess::allows(7, 3, 7, 3));
        $this->assertTrue(TicketAccess::allows(7, 0, 7, 3), 'leaving the organization never hides your own tickets');
    }

    public function testColleaguesTicketVisibleOnlyWhenTheOrganizationShares(): void
    {
        $this->assertTrue(TicketAccess::allows(8, 3, 7, 3));
        $this->assertFalse(TicketAccess::allows(8, 0, 7, 3), 'sharing off (or viewer not in a sharing org)');
    }

    public function testAnotherOrganizationOrNoneIsNeverVisible(): void
    {
        $this->assertFalse(TicketAccess::allows(8, 3, 9, 4));
        $this->assertFalse(TicketAccess::allows(8, 3, 9, null), 'a requester outside any organization');
    }

    public function testMissingIdsAreRefused(): void
    {
        $this->assertFalse(TicketAccess::allows(0, 0, 0, null), 'no viewer and no requester must not match each other');
        $this->assertFalse(TicketAccess::allows(0, 3, 7, 3));
        $this->assertFalse(TicketAccess::allows(8, 3, 0, 3));
    }

    public function testIsRequester(): void
    {
        $this->assertTrue(TicketAccess::isRequester(['id' => 7], ['requester_id' => '7']));
        $this->assertFalse(TicketAccess::isRequester(['id' => 8], ['requester_id' => 7]));
        $this->assertFalse(TicketAccess::isRequester([], ['requester_id' => 0]), 'nobody owns an ownerless ticket');
    }
}
