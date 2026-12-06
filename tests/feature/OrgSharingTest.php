<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\TicketIntake;
use CodeIgniter\Test\TestResponse;
use Tests\Support\FeatureTestCase;

/**
 * Organizations with "Members can see each other's tickets" switched on:
 * colleagues see and reply to each other's tickets (portal, files, API
 * tokens, email), but never rate or reopen them, never see internal notes,
 * and lose the access the moment the option is switched off.
 *
 * Seeded fixtures (see TicketHubSeeder):
 *   Jordan Whitfield id 7, Requester — raised INC-2097 (Pending)
 *   Camille Roy      id 8, Requester — Jordan's colleague in these tests
 *   Ben Osei         id 9, Requester — in a different organization
 *
 * @internal
 */
final class OrgSharingTest extends FeatureTestCase
{
    private const TICKET  = 'INC-2097';
    private const JORDAN  = 7;
    private const CAMILLE = 8;
    private const BEN     = 9;

    private int $orgId   = 0;
    private int $otherId = 0;

    /**
     * @var list<string>
     */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $now = date('Y-m-d H:i:s');
        $this->db->table('organizations')->insert(['name' => 'Acme Finance', 'share_tickets' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->orgId = (int) $this->db->insertID();
        $this->db->table('organizations')->insert(['name' => 'Other Co', 'share_tickets' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->otherId = (int) $this->db->insertID();

        $this->db->table('users')->whereIn('id', [self::JORDAN, self::CAMILLE])->update(['org_id' => $this->orgId]);
        $this->db->table('users')->where('id', self::BEN)->update(['org_id' => $this->otherId]);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $f) {
            @unlink(WRITEPATH . 'uploads/tickets/' . $f);
        }
        parent::tearDown();
    }

    private function share(bool $on): void
    {
        $this->db->table('organizations')->where('id', $this->orgId)->update(['share_tickets' => $on ? 1 : 0]);
    }

    private function ticket(): array
    {
        $t = $this->db->table('tickets')->where('code', self::TICKET)->get()->getRowArray();
        $this->assertNotNull($t, 'Seeded ticket ' . self::TICKET . ' missing');

        return $t;
    }

    private function messagesBy(int $userId): int
    {
        return $this->db->table('ticket_messages')->where('ticket_id', $this->ticket()['id'])->where('user_id', $userId)->countAllResults();
    }

    public function testFixtureAssumptionsHold(): void
    {
        $this->assertSame(self::JORDAN, (int) $this->ticket()['requester_id']);
        $this->assertSame('Requester', $this->userByEmail('camille.roy@tickethub.co')['role']);
        $this->assertSame(self::CAMILLE, (int) $this->userByEmail('camille.roy@tickethub.co')['id']);
        $this->assertSame(self::BEN, (int) $this->userByEmail('ben.osei@tickethub.co')['id']);
    }

    // ------------------------------------------------------------- portal

    public function testColleagueSeesAndRepliesWhenSharingIsOn(): void
    {
        $session = $this->sessionFor(self::CAMILLE);

        $page = $this->withSession($session)->get('portal/tickets/' . self::TICKET);
        $page->assertOK();
        $page->assertSee('Payroll system rejecting my sign-in');

        $list = $this->withSession($session)->get('portal/tickets', ['scope' => 'org']);
        $list->assertOK();
        $list->assertSee(self::TICKET);
        $list->assertSee('Jordan Whitfield');

        $mine = $this->withSession($session)->get('portal/tickets');
        $mine->assertDontSee(self::TICKET);

        $search = $this->withSession($session)->get('portal/search', ['q' => 'payroll']);
        $search->assertSee(self::TICKET);

        $this->postForm('portal/tickets/' . self::TICKET . '/reply', ['body' => 'Same problem on my machine.'], $session)
            ->assertRedirectTo('/portal/tickets/' . self::TICKET);

        $row = $this->db->table('ticket_messages')->where('ticket_id', $this->ticket()['id'])->where('user_id', self::CAMILLE)->get()->getRowArray();
        $this->assertNotNull($row, 'the reply is stored, attributed to the colleague');
        $this->assertSame('reply', $row['kind']);
    }

    public function testColleagueIsShutOutWhenSharingIsOff(): void
    {
        $this->share(false);
        $session = $this->sessionFor(self::CAMILLE);

        $this->withSession($session)->get('portal/tickets/' . self::TICKET)->assertRedirectTo('/portal/tickets');
        $this->withSession($session)->get('portal/tickets', ['scope' => 'org'])->assertDontSee(self::TICKET);
        $this->withSession($session)->get('portal/search', ['q' => 'payroll'])->assertDontSee(self::TICKET);

        $this->postForm('portal/tickets/' . self::TICKET . '/reply', ['body' => 'Should not land'], $session)
            ->assertRedirectTo('/portal/tickets');
        $this->assertSame(0, $this->messagesBy(self::CAMILLE));
    }

    public function testSomeoneInAnotherOrganizationCannotSeeIt(): void
    {
        $session = $this->sessionFor(self::BEN);

        $this->withSession($session)->get('portal/tickets/' . self::TICKET)->assertRedirectTo('/portal/tickets');
        $this->postForm('portal/tickets/' . self::TICKET . '/reply', ['body' => 'Should not land'], $session)
            ->assertRedirectTo('/portal/tickets');
        $this->assertSame(0, $this->messagesBy(self::BEN));
    }

    public function testColleagueCannotRateOrReopen(): void
    {
        $this->db->table('tickets')->where('code', self::TICKET)->update([
            'status' => 'Resolved', 'resolved_at' => date('Y-m-d H:i:s', time() - 3600), 'csat_score' => null, 'csat_comment' => null,
        ]);
        $session = $this->sessionFor(self::CAMILLE);

        $page = $this->withSession($session)->get('portal/tickets/' . self::TICKET);
        $page->assertOK();
        $this->assertStringNotContainsString('/portal/tickets/' . self::TICKET . '/rate', (string) $page->response()->getBody(), 'no rating form for a colleague');

        $this->postForm('portal/tickets/' . self::TICKET . '/rate', ['score' => 1], $session);
        $this->assertNull($this->ticket()['csat_score'], 'a colleague does not get a vote');

        $this->postForm('portal/tickets/' . self::TICKET . '/reply', ['body' => 'Reopen please'], $session);
        $this->assertSame('Resolved', $this->ticket()['status'], 'a colleague cannot reopen it');
        $this->assertSame(0, $this->messagesBy(self::CAMILLE));

        // The requester still can.
        $this->postForm('portal/tickets/' . self::TICKET . '/rate', ['score' => 5], $this->sessionFor(self::JORDAN));
        $this->assertSame(5, (int) $this->ticket()['csat_score']);
    }

    // -------------------------------------------------------------- files

    private function attach(string $kind): string
    {
        $dir = WRITEPATH . 'uploads/tickets';
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $name = bin2hex(random_bytes(16)) . '.txt';
        file_put_contents($dir . '/' . $name, 'hello');
        $this->files[] = $name;
        $this->db->table('ticket_messages')->insert([
            'ticket_id'   => $this->ticket()['id'], 'kind' => $kind, 'user_id' => 5, 'body' => 'See attached',
            'attachments' => json_encode([['n' => 'log.txt', 'f' => $name, 's' => 5]]), 'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $name;
    }

    public function testColleagueGetsReplyAttachmentsButNeverInternalNoteOnes(): void
    {
        $public  = $this->attach('reply');
        $private = $this->attach('note');
        $session = $this->sessionFor(self::CAMILLE);

        $this->withSession($session)->get('files/' . $public)->assertStatus(200);
        $this->withSession($session)->get('files/' . $private)->assertStatus(403);

        $this->share(false);
        $this->withSession($session)->get('files/' . $public)->assertStatus(403);
    }

    // ---------------------------------------------------------------- API

    private function token(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $this->db->table('api_tokens')->insert([
            'user_id' => $userId, 'name' => 'phpunit', 'token_hash' => hash('sha256', $token), 'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $token;
    }

    private function json(TestResponse $result): array
    {
        $decoded = json_decode((string) $result->response()->getBody(), true);
        $this->assertIsArray($decoded, 'Response is not JSON: ' . $result->response()->getBody());

        return $decoded;
    }

    public function testRequesterTokenSeesOrganizationTicketsOnlyWhenSharing(): void
    {
        $token = $this->token(self::CAMILLE);
        $auth  = ['Authorization' => 'Bearer ' . $token];
        $this->db->table('ticket_messages')->insert([
            'ticket_id'   => $this->ticket()['id'], 'kind' => 'note', 'user_id' => 5, 'body' => 'INTERNAL ONLY',
            'attachments' => '[]', 'created_at' => date('Y-m-d H:i:s'),
        ]);

        $list = $this->json($this->withHeaders($auth)->get('api/tickets', ['per_page' => 100]));
        $this->assertContains(self::TICKET, array_column($list['data'], 'code'));
        $this->assertSame([], array_values(array_diff(array_unique(array_column($list['data'], 'requester_id')), [self::JORDAN, self::CAMILLE])), 'only the organization\'s tickets');

        $show = $this->withHeaders($auth)->get('api/tickets/' . self::TICKET);
        $show->assertStatus(200);
        $this->assertNotContains('note', array_column($this->json($show)['messages'], 'kind'), 'internal notes stay hidden');

        $this->share(false);
        $list = $this->json($this->withHeaders($auth)->get('api/tickets', ['per_page' => 100]));
        $this->assertNotContains(self::TICKET, array_column($list['data'], 'code'));
        $this->withHeaders($auth)->get('api/tickets/' . self::TICKET)->assertStatus(404);
    }

    // -------------------------------------------------------------- email

    public function testEmailedReplyFromAColleagueIsAcceptedOnlyWhenSharing(): void
    {
        $on = (new TicketIntake())->inboundEmail('camille.roy@tickethub.co', 'Re: [' . self::TICKET . '] Payroll sign-in', 'Me too, since this morning.');
        $this->assertSame('replied', $on['action'], $on['reason']);
        $this->assertSame(self::TICKET, $on['ticket']);
        $this->assertSame(1, $this->messagesBy(self::CAMILLE));

        $this->share(false);
        $off = (new TicketIntake())->inboundEmail('camille.roy@tickethub.co', 'Re: [' . self::TICKET . '] Payroll sign-in', 'Still broken.');
        $this->assertSame('created', $off['action'], $off['reason']);
        $this->assertNotSame(self::TICKET, $off['ticket']);
        $this->assertSame(1, $this->messagesBy(self::CAMILLE), 'nothing more was added to the colleague\'s ticket');
    }
}
