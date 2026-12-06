<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\FeatureTestCase;

/**
 * A supervisor or administrator cannot sign off a service request they
 * raised on someone else's behalf (ticket_approvals.requested_by), nor one
 * that is for them; another decider can.
 *
 * Fixtures (TicketHubSeeder): Maya id 1 Administrator, Devin Agent in
 * group 1, Jordan id 7 Requester. SR-4379 is group 1, requested by Jordan.
 *
 * @internal
 */
final class ApprovalSelfDecisionTest extends FeatureTestCase
{
    private const CODE = 'SR-4379';

    private function ticket(): array
    {
        $t = $this->db->table('tickets')->where('code', self::CODE)->get()->getRowArray();
        $this->assertNotNull($t, 'Seeded ticket ' . self::CODE . ' missing');

        return $t;
    }

    /**
     * A pending approval on SR-4379 raised by $raisedBy; returns its id.
     */
    private function pendingApprovalRaisedBy(int $raisedBy): int
    {
        $this->db->table('ticket_approvals')->where('ticket_id', (int) $this->ticket()['id'])->delete();
        $this->db->table('tickets')->where('code', self::CODE)->update(['status' => 'Pending']);
        $this->db->table('ticket_approvals')->insert([
            'ticket_id' => (int) $this->ticket()['id'], 'required_of' => 'Manager', 'requested_by' => $raisedBy,
            'status'    => 'Pending', 'created_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function approvalStatus(int $id): string
    {
        return (string) $this->db->table('ticket_approvals')->where('id', $id)->get()->getRow()->status;
    }

    public function testRaiserCannotApproveTheirOwnOnBehalfRequest(): void
    {
        $maya    = (int) $this->userByEmail('maya.ortiz@tickethub.co')['id'];
        $id      = $this->pendingApprovalRaisedBy($maya);
        $session = $this->sessionFor($maya);

        $this->postForm('app/tickets/' . self::CODE . '/approve', [], $session)
            ->assertRedirectTo('/app/tickets/' . self::CODE);
        $this->assertSame('Pending', $this->approvalStatus($id));

        $this->postForm('app/tickets/' . self::CODE . '/reject', [], $session);
        $this->assertSame('Pending', $this->approvalStatus($id));
        $this->assertSame('Pending', $this->ticket()['status']);

        // ...and the page offers no Approve button to them.
        $this->withSession($session)->get('app/tickets/' . self::CODE)
            ->assertDontSee('/tickets/' . self::CODE . '/approve');
    }

    public function testAnotherDeciderCanApprove(): void
    {
        $maya  = (int) $this->userByEmail('maya.ortiz@tickethub.co')['id'];
        $devin = (int) $this->userByEmail('devin.park@tickethub.co')['id'];
        $this->db->table('users')->where('id', $devin)->update(['role' => 'Supervisor']);
        $id = $this->pendingApprovalRaisedBy($devin);

        $this->postForm('app/tickets/' . self::CODE . '/approve', [], $this->sessionFor($maya));

        $this->assertSame('Approved', $this->approvalStatus($id));
    }
}
