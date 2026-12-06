<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\ApiRequests;
use Tests\Support\FeatureTestCase;

/**
 * JSON API, ticket side, beyond tests/feature/ApiTest.php: PATCH
 * api/tickets/{code} (fields, permissions, 422/403/409), what a requester's
 * token can reach, api/me, token expiry/revocation per token, and the
 * 120-requests-per-minute limit.
 *
 * Fixtures (TicketHubSeeder): Maya id 1 Administrator; Devin id 2 Agent in
 * group 1; Priya id 3 Agent in group 2; Jordan id 7 Requester (INC-2097,
 * INC-2093, SR-4379); INC-2088 is group 1 assigned to Devin; INC-2098 is
 * group 2 assigned to Priya; INC-2097 carries an internal note.
 *
 * @internal
 */
final class ApiTicketsTest extends FeatureTestCase
{
    use ApiRequests;

    private string $admin;
    private string $agent;
    private string $requester;

    protected function setUp(): void
    {
        parent::setUp();
        // Keep seeded automations from adding their own edits to PATCHed tickets.
        $this->db->table('automations')->where('active', 1)->update(['active' => 0]);
        $this->admin     = $this->token(1);
        $this->agent     = $this->token(2);
        $this->requester = $this->token(7);
    }

    private function ticket(string $code): array
    {
        $t = $this->db->table('tickets')->where('code', $code)->get()->getRowArray();
        $this->assertNotNull($t, 'Seeded ticket ' . $code . ' missing');

        return $t;
    }

    /* --------------------------------------------------- PATCH: who */

    public function testRequesterCannotChangeTicketsEvenTheirOwn(): void
    {
        $this->assertApiError($this->apiJson($this->requester)->patch('api/tickets/INC-2097', ['priority' => 'Urgent']), 403, 'Only agents can change tickets');
        $this->assertApiError($this->apiJson($this->requester)->patch('api/tickets/INC-2098', ['priority' => 'Urgent']), 404, 'Ticket not found');
        $this->assertSame('Medium', $this->ticket('INC-2097')['priority']);
    }

    public function testAgentCannotTouchAnotherTeamsTicket(): void
    {
        $this->assertApiError($this->apiJson($this->agent)->patch('api/tickets/INC-2098', ['priority' => 'Low']), 404, 'Ticket not found');
        $this->assertSame('High', $this->ticket('INC-2098')['priority']);
    }

    public function testAgentCannotAssignOrMoveOutsideTheirTeam(): void
    {
        $this->assertApiError($this->apiJson($this->agent)->patch('api/tickets/INC-2088', ['agent_id' => 3]), 403, 'You cannot assign this ticket to that person');
        $this->assertApiError($this->apiJson($this->agent)->patch('api/tickets/INC-2088', ['group_id' => 2]), 403, 'You cannot move this ticket into that group');
        $this->assertApiError($this->apiJson($this->agent)->patch('api/tickets/INC-2088', ['agent_id' => 9]), 422, 'agent_id does not match an active agent');
        $this->assertApiError($this->apiJson($this->agent)->patch('api/tickets/INC-2088', ['group_id' => 99]), 422, 'group_id does not match a group');

        $t = $this->ticket('INC-2088');
        $this->assertSame([2, 1], [(int) $t['agent_id'], (int) $t['group_id']]);

        // An administrator may hand it anywhere.
        $moved = $this->body($this->apiJson($this->admin)->patch('api/tickets/INC-2088', ['group_id' => 2, 'agent_id' => 3]));
        $this->assertSame([2, 3], [$moved['group_id'], $moved['agent_id']]);
    }

    /* --------------------------------------------------- PATCH: what */

    public function testOnlyDocumentedFieldsCanBeChanged(): void
    {
        $result = $this->apiJson($this->agent)->patch('api/tickets/INC-2088', ['requester_id' => 9, 'code' => 'INC-0001', 'escalated' => 1]);

        $result->assertStatus(422);
        $this->assertStringStartsWith('Nothing to change — send one of: status, priority, type, category, subject, agent_id, group_id, tags', $this->body($result)['error']);
        $t = $this->ticket('INC-2088');
        $this->assertSame([12, 0], [(int) $t['requester_id'], (int) $t['escalated']]);
    }

    public function testInvalidValuesAre422(): void
    {
        $code = 'api/tickets/INC-2088';

        $this->assertApiError($this->apiJson($this->agent)->patch($code, ['priority' => 'Critical']), 422, 'priority must be one of Urgent, High, Medium, Low');
        $this->assertApiError($this->apiJson($this->agent)->patch($code, ['type' => 'Problem']), 422, 'type must be one of Incident, Service request');
        $this->assertStringStartsWith('status must be one of', $this->body($this->apiJson($this->agent)->patch($code, ['status' => 'Done']))['error']);
        $this->assertApiError($this->apiJson($this->agent)->patch($code, ['subject' => '   ']), 422, 'subject cannot be empty');
        $this->assertApiError($this->apiJson($this->agent)->patch($code, ['tags' => 5]), 422, 'tags must be an array of strings');
    }

    public function testOneBadFieldRejectsTheWholePatch(): void
    {
        $this->apiJson($this->agent)->patch('api/tickets/INC-2088', ['priority' => 'Urgent', 'type' => 'Problem'])->assertStatus(422);

        $this->assertSame('Low', $this->ticket('INC-2088')['priority']);
    }

    public function testValidPatchUpdatesNotesAndAudits(): void
    {
        $t      = $this->ticket('INC-2088');
        $result = $this->apiJson($this->agent)->patch('api/tickets/INC-2088', [
            'priority' => 'High', 'subject' => '  Teams audio drops in big meetings ', 'tags' => 'Teams, audio  Audio',
        ]);

        $result->assertStatus(200);
        $body = $this->body($result);
        $this->assertSame('High', $body['priority']);
        $this->assertSame('Teams audio drops in big meetings', $body['subject']);
        $this->assertSame(['teams', 'audio'], $body['tags']);

        $notes = array_column($this->db->table('ticket_messages')->where('ticket_id', $t['id'])->where('kind', 'system')->get()->getResultArray(), 'body');
        $this->assertContains('Priority set to High', $notes);
        $this->assertContains('Subject edited', $notes);
        $this->assertContains('Tags set to teams, audio', $notes);
        $this->assertSame(1, $this->db->table('audit_log')->where('action', 'api.ticket_updated')->countAllResults());
    }

    public function testResolvingStampsResolvedAtAndReopeningClearsIt(): void
    {
        $resolved = $this->body($this->apiJson($this->agent)->patch('api/tickets/INC-2088', ['status' => 'Resolved']));
        $this->assertSame('Resolved', $resolved['status']);
        $this->assertNotNull($resolved['resolved_at']);

        $reopened = $this->body($this->apiJson($this->agent)->patch('api/tickets/INC-2088', ['status' => 'Open']));
        $this->assertSame('Open', $reopened['status']);
        $this->assertNull($reopened['resolved_at']);
        $this->assertSame(1, (int) $this->ticket('INC-2088')['reopen_count']);
    }

    public function testApprovalGuardsApplyToTheApi(): void
    {
        // A request still waiting on its approver cannot be finished...
        $pending = $this->ticket('SR-4382');
        $this->db->table('ticket_approvals')->insert([
            'ticket_id' => (int) $pending['id'], 'required_of' => 'Manager', 'status' => 'Pending', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->assertApiError(
            $this->apiJson($this->admin)->patch('api/tickets/SR-4382', ['status' => 'Resolved']),
            409,
            'This request is still waiting on an approval; approve or reject it first'
        );
        $this->assertSame('Open', $this->ticket('SR-4382')['status']);

        // ...and a rejected one cannot be reopened.
        $rejected = $this->ticket('SR-4379');
        $this->db->table('ticket_approvals')->insert([
            'ticket_id' => (int) $rejected['id'], 'required_of' => 'Manager', 'status' => 'Rejected', 'decided_by' => 1,
            'created_at' => date('Y-m-d H:i:s'), 'decided_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('tickets')->where('id', $rejected['id'])->update(['status' => 'Closed']);
        $this->assertApiError(
            $this->apiJson($this->admin)->patch('api/tickets/SR-4379', ['status' => 'Open']),
            409,
            'This request was rejected, so it stays closed; raise a new request instead'
        );
        $this->assertSame('Closed', $this->ticket('SR-4379')['status']);
    }

    public function testMalformedPatchBodyIsBadRequest(): void
    {
        $result = $this->withHeaders(['Authorization' => 'Bearer ' . $this->agent, 'Content-Type' => 'application/json'])
            ->withBody('{"priority": ')
            ->patch('api/tickets/INC-2088');

        $this->assertApiError($result, 400, 'Invalid JSON body');
    }

    /* ---------------------------------------------- requester token scope */

    public function testRequesterTokenListsOnlyTheirOwnTickets(): void
    {
        $mine = array_column($this->db->table('tickets')->where('requester_id', 7)->orderBy('id', 'DESC')->get()->getResultArray(), 'code');

        $result = $this->api($this->requester)->get('api/tickets', ['per_page' => 100]);

        $data = $this->assertPage($result, 1, 100, count($mine));
        $this->assertSame($mine, array_column($data, 'code'));
        $this->assertApiError($this->api($this->requester)->get('api/tickets/INC-2098'), 404, 'Ticket not found');
        $this->assertApiError($this->api($this->requester)->get('api/tickets/INC-2098/messages'), 404, 'Ticket not found');
    }

    public function testRequesterNeverSeesInternalNotes(): void
    {
        $asRequester = $this->body($this->api($this->requester)->get('api/tickets/INC-2097/messages'));
        $asAgent     = $this->body($this->api($this->admin)->get('api/tickets/INC-2097/messages'));

        $this->assertSame(['data', 'page', 'per_page', 'total'], array_keys($asRequester));
        $this->assertNotContains('note', array_column($asRequester['data'], 'kind'));
        $this->assertContains('note', array_column($asAgent['data'], 'kind'));
        $this->assertSame($asAgent['total'] - 1, $asRequester['total']);
        $this->assertNotContains('note', array_column($this->body($this->api($this->requester)->get('api/tickets/INC-2097'))['messages'], 'kind'));
    }

    public function testRequesterCannotActForOthersOrWriteNotes(): void
    {
        $this->assertApiError(
            $this->apiJson($this->requester)->post('api/tickets', ['subject' => 'For Camille', 'body' => 'x', 'requester_id' => 8]),
            403,
            'You can only raise tickets as yourself'
        );
        $this->assertApiError($this->apiJson($this->requester)->post('api/tickets/INC-2097/reply', ['body' => 'psst', 'kind' => 'note']), 403, 'Only agents can add private notes');
        $this->assertApiError($this->apiJson($this->requester)->post('api/tickets/INC-2098/reply', ['body' => 'hello?']), 404, 'Ticket not found');

        $own = $this->apiJson($this->requester)->post('api/tickets', ['subject' => 'My own', 'body' => 'x']);
        $own->assertStatus(201);
        $this->assertSame(7, $this->body($own)['requester_id']);
    }

    /* ------------------------------------------------------ api/me, tokens */

    public function testMeDescribesTheTokensUser(): void
    {
        $expires = date('Y-m-d H:i:s', time() + 7 * 86400);
        $token   = $this->token(2, $expires);

        $me = $this->body($this->api($token)->get('api/me'));

        $this->assertSame(2, $me['id']);
        $this->assertSame('Agent', $me['role']);
        $this->assertSame(['id' => 1, 'name' => 'Service Desk'], $me['group']);
        $this->assertTrue($me['is_agent']);
        $this->assertFalse($me['is_admin']);
        $this->assertSame($this->tokenId($token), $me['token']['id']);
        $this->assertSame($expires, $me['token']['expires_at']);
        $this->assertArrayNotHasKey('token_hash', $me['token']);
    }

    public function testExpiryAndRevocationApplyPerTokenOnEveryEndpoint(): void
    {
        $expired = $this->token(1, date('Y-m-d H:i:s', time() - 1));
        $revoked = $this->token(1);
        $this->db->table('api_tokens')->where('id', $this->tokenId($revoked))->update(['revoked_at' => date('Y-m-d H:i:s')]);
        $users = $this->db->table('users')->countAllResults();

        $this->assertApiError($this->apiJson($expired)->post('api/users', ['name' => 'Late', 'email' => 'late@example.org']), 401, 'Token has expired');
        $this->assertApiError($this->apiJson($revoked)->patch('api/users/7', ['title' => 'x']), 401, 'Invalid or revoked token');
        $this->assertApiError($this->api($revoked)->get('api/me'), 401, 'Invalid or revoked token');
        $this->assertSame($users, $this->db->table('users')->countAllResults());

        // The same person's other token is unaffected.
        $this->api($this->admin)->get('api/me')->assertStatus(200);
    }

    public function testBearerSchemeIsRequired(): void
    {
        $this->withHeaders(['Authorization' => 'Basic ' . base64_encode('maya:password')])->get('api/me')->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Token ' . $this->admin])->get('api/me')->assertStatus(401);
        $this->withHeaders(['Authorization' => 'bearer ' . $this->admin])->get('api/me')->assertStatus(200);
    }

    /* ------------------------------------------------------- rate limiting */

    public function testEachTokenIsLimitedTo120RequestsAMinute(): void
    {
        $throttler = service('throttler');
        $throttler->setTestTime(time()); // frozen clock: no refill mid-test
        $key = 'api_token_' . $this->tokenId($this->agent);

        // Real requests draw from the same bucket as the rest.
        $this->api($this->agent)->get('api/me')->assertStatus(200);
        $this->api($this->agent)->get('api/me')->assertStatus(200);
        for ($i = 0; $i < 118; $i++) {
            $this->assertTrue($throttler->check($key, 120, MINUTE), 'request ' . ($i + 3) . ' of 120');
        }

        $limited = $this->api($this->agent)->get('api/me');

        $this->assertApiError($limited, 429, 'Rate limit exceeded: 120 requests per minute per token');
        $this->assertGreaterThanOrEqual(1, (int) $limited->response()->getHeaderLine('Retry-After'));
        // Another token — even the same person's — has its own bucket.
        $this->api($this->token(2))->get('api/me')->assertStatus(200);
    }
}
