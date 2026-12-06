<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FeatureTestCase;

/**
 * The workspace screens (changes, problems, assets, knowledge base, catalog,
 * search, requester history, announcements, new tickets) and the portal's
 * knowledge base, catalog and new-ticket form: each renders its own content
 * for the roles it is meant for, and turns the others away.
 *
 * Seeded people: Maya id 1 Administrator, Priya id 3 Agent (group 2),
 * Jordan id 7 Requester.
 *
 * @internal
 */
final class RoleAccessTest extends FeatureTestCase
{
    private const MAYA   = 1;
    private const PRIYA  = 3;
    private const JORDAN = 7;

    private function page(string $path, int $userId): string
    {
        $result = $this->withSession($this->sessionFor($userId))->get($path);
        $result->assertOK();

        return $result->response()->getBody();
    }

    #[DataProvider('workspacePages')]
    public function testAgentsAndAdministratorsSeeTheWorkspacePage(string $path, string $marker): void
    {
        $this->assertStringContainsString($marker, $this->page($path, self::PRIYA));
        $this->assertStringContainsString($marker, $this->page($path, self::MAYA));
    }

    #[DataProvider('workspacePages')]
    public function testRequestersAreSentToThePortal(string $path, string $marker): void
    {
        $this->withSession($this->sessionFor(self::JORDAN))->get($path)->assertRedirectTo('/portal');
    }

    #[DataProvider('workspacePages')]
    public function testSignedOutVisitorsAreSentToSignIn(string $path, string $marker): void
    {
        $this->withSession([])->get($path)->assertRedirectTo('/login');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function workspacePages(): iterable
    {
        return [
            'changes'           => ['app/changes', 'CHG-0311'],
            'one change'        => ['app/changes/1', 'Firmware upgrade'],
            'problems'          => ['app/problems', 'PRB-0044'],
            'assets'            => ['app/assets', 'AST-0912'],
            'knowledge base'    => ['app/kb', 'Connect to VPN from a personal network'],
            'service catalog'   => ['app/catalog', 'New laptop'],
            'dashboard'         => ['app/dashboard', 'Planned VPN maintenance'],
            'command palette'   => ['app/search?q=vpn', 'Cannot connect to VPN from home'],
            'requester history' => ['app/users/7/history', 'data-modal-title'],
        ];
    }

    public function testDraftArticlesStayInTheWorkspace(): void
    {
        $this->assertStringContainsString('Meeting room AV troubleshooting', $this->page('app/kb', self::PRIYA));
        $portal = $this->page('portal/kb', self::JORDAN);
        $this->assertStringContainsString('Connect to VPN from a personal network', $portal);
        $this->assertStringNotContainsString('Meeting room AV troubleshooting', $portal);
    }

    public function testRequesterHistoryIsScopedToTheAgentsGroups(): void
    {
        // Jordan's tickets are all in group 1; Priya works in group 2.
        $this->assertStringContainsString('3&#x20;in&#x20;total', $this->page('app/users/7/history', self::MAYA));
        $this->assertStringContainsString('0&#x20;in&#x20;total', $this->page('app/users/7/history', self::PRIYA));
    }

    public function testPortalPagesRenderForRequesters(): void
    {
        $this->assertStringContainsString('New laptop', $this->page('portal/catalog', self::JORDAN));
        $new = $this->page('portal/new', self::JORDAN);
        $this->assertStringContainsString('name="subject"', $new);
        $this->assertStringContainsString('AST-0912', $new, 'Jordan can pick his own laptop as the affected asset');
    }

    public function testPortalPagesNeedASignIn(): void
    {
        foreach (['portal/kb', 'portal/catalog', 'portal/new'] as $path) {
            $this->withSession([])->get($path)->assertRedirectTo('/login');
        }
    }

    public function testARequesterRaisesATicketFromThePortal(): void
    {
        $category = $this->db->table('ticket_fields')->where('label', 'Category')->get()->getRowArray();

        $result = $this->postForm('portal/new', [
            'subject'               => 'Monitor flickers', 'body' => 'The left monitor flickers every few seconds.', 'priority' => 'Low',
            'cf_' . $category['id'] => 'Hardware',
        ], $this->sessionFor(self::JORDAN));

        $t = $this->db->table('tickets')->where('subject', 'Monitor flickers')->get()->getRowArray();
        $this->assertNotNull($t);
        $this->assertSame(self::JORDAN, (int) $t['requester_id']);
        $this->assertSame('Portal', $t['source']);
        $result->assertRedirectTo('/portal/tickets/' . $t['code']);
    }

    public function testAnAgentRaisesATicketForARequesterButARequesterCannotUseTheWorkspaceForm(): void
    {
        $this->postForm('app/tickets', [
            'subject' => 'Badge does not open floor 3', 'body' => 'Reported at the front desk.', 'requester_id' => self::JORDAN, 'group_id' => 2,
        ], $this->sessionFor(self::PRIYA))->assertRedirect();
        $this->seeInDatabase('tickets', ['subject' => 'Badge does not open floor 3', 'requester_id' => self::JORDAN]);

        $this->postForm('app/tickets', [
            'subject' => 'Sneaky workspace ticket', 'body' => 'x', 'requester_id' => 8,
        ], $this->sessionFor(self::JORDAN))->assertRedirectTo('/portal');
        $this->dontSeeInDatabase('tickets', ['subject' => 'Sneaky workspace ticket']);
    }

    public function testOnlySupervisorsAndAdministratorsPostAnnouncements(): void
    {
        $this->postForm('app/announcements', ['title' => 'Agent headline', 'body' => 'From an agent'], $this->sessionFor(self::PRIYA));
        $this->dontSeeInDatabase('announcements', ['title' => 'Agent headline']);

        $this->postForm('app/announcements', ['title' => 'Requester headline', 'body' => 'x'], $this->sessionFor(self::JORDAN))
            ->assertRedirectTo('/portal');
        $this->dontSeeInDatabase('announcements', ['title' => 'Requester headline']);

        $this->postForm('app/announcements', ['title' => 'Office closed Monday', 'body' => 'Public holiday.', 'level' => 'warn'], $this->sessionFor(self::MAYA));
        $this->seeInDatabase('announcements', ['title' => 'Office closed Monday', 'level' => 'warn', 'user_id' => self::MAYA]);
        $this->assertStringContainsString('Office closed Monday', $this->page('app/dashboard', self::PRIYA));
    }

    public function testAgentsAreKeptOutOfTheAdminArea(): void
    {
        foreach (['app/admin', 'app/admin/sla', 'app/admin/data', 'app/admin/canned'] as $path) {
            $this->withSession($this->sessionFor(self::PRIYA))->get($path)->assertRedirectTo('/app/dashboard');
            $this->withSession($this->sessionFor(self::JORDAN))->get($path)->assertRedirectTo('/portal');
        }
    }
}
