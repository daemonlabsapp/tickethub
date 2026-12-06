<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\Groups;
use App\Libraries\Settings;
use App\Libraries\TicketIntake;
use Tests\Support\FeatureTestCase;

/**
 * The default team (App\Libraries\Groups): a setting that names a team that
 * is gone, or no team at all, never reaches the groups foreign key.
 *
 * Fixtures (TicketHubSeeder): Maya id 1 Administrator, Jordan id 7 Requester,
 * five teams.
 *
 * @internal
 */
final class DefaultTeamTest extends FeatureTestCase
{
    private function firstGroupId(): int
    {
        return (int) $this->db->table('groups')->selectMin('id')->get()->getRow()->id;
    }

    /**
     * A desk with no teams: tickets and users let go of theirs first.
     */
    private function removeAllTeams(): void
    {
        $this->db->query('SET FOREIGN_KEY_CHECKS = 0');
        $this->db->table('tickets')->truncate();
        $this->db->table('routing_rules')->truncate();
        $this->db->table('users')->update(['group_id' => null]);
        $this->db->table('groups')->truncate();
        $this->db->query('SET FOREIGN_KEY_CHECKS = 1');
        Settings::set('default_group_id', '1');
    }

    public function testTheSettingIsUsedWhenItsTeamExists(): void
    {
        $id = $this->firstGroupId() + 1;
        Settings::set('default_group_id', (string) $id);

        $this->assertSame($id, Groups::defaultId());
    }

    public function testASettingNamingAMissingTeamFallsBackToTheFirstAndIsRepaired(): void
    {
        Settings::set('default_group_id', '999');

        $this->assertSame($this->firstGroupId(), Groups::defaultId());
        $this->assertSame((string) $this->firstGroupId(), Settings::get('default_group_id'));
    }

    public function testWithNoTeamsThereIsNoDefaultUnlessOneMayBeCreated(): void
    {
        $this->removeAllTeams();

        $this->assertNull(Groups::defaultId());
        $this->assertSame(0, $this->db->table('groups')->countAllResults());

        $id = Groups::defaultId(true);
        $this->assertNotNull($id);
        $this->assertSame('Service Desk', $this->db->table('groups')->where('id', $id)->get()->getRow()->name);
        $this->assertSame((string) $id, Settings::get('default_group_id'));
    }

    public function testANewDeskWithNoTeamsCanTakeItsFirstTicket(): void
    {
        $this->removeAllTeams();

        $t = (new TicketIntake())->create([
            'subject' => 'First ticket', 'body' => 'Hello', 'requester_id' => 7, 'source' => 'Portal',
        ]);

        $this->assertSame('Service Desk', $this->db->table('groups')->where('id', $t['group_id'])->get()->getRow()->name);
    }

    public function testATicketForATeamThatIsGoneGoesToTheDefaultTeam(): void
    {
        $t = (new TicketIntake())->create([
            'subject' => 'Template team deleted', 'body' => 'x', 'requester_id' => 7, 'group_id' => 999,
        ]);

        $this->assertSame(Groups::defaultId(), (int) $t['group_id']);
    }

    public function testAnAgentInvitedWithoutATeamJoinsTheDefaultTeam(): void
    {
        $this->postForm('app/admin/agents', ['name' => 'New Agent', 'email' => 'new.agent@example.com', 'role' => 'Agent'], $this->sessionFor(1))
            ->assertRedirect();

        $u = $this->userByEmail('new.agent@example.com');
        $this->assertSame(Groups::defaultId(), (int) $u['group_id']);
    }

    public function testAnAgentInvitedIntoAMissingTeamJoinsTheDefaultTeam(): void
    {
        $this->postForm('app/admin/agents', ['name' => 'Ghost Team', 'email' => 'ghost.team@example.com', 'role' => 'Agent', 'group_id' => '999'], $this->sessionFor(1))
            ->assertRedirect();

        $this->assertSame(Groups::defaultId(), (int) $this->userByEmail('ghost.team@example.com')['group_id']);
    }
}
