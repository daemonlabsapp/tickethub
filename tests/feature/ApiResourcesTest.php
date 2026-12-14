<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\ApiRequests;
use Tests\Support\FeatureTestCase;

/**
 * The JSON API beyond tickets: users, organizations, knowledge base,
 * assets, changes and problems — who may read and write each, the 422s for
 * bad input, and the {data, page, per_page, total} list shape.
 *
 * Fixtures (TicketHubSeeder): Maya id 1 Administrator; Devin id 2 Agent
 * (group 1); Priya id 3 Agent (group 2); Jordan id 7 Requester owning asset
 * AST-0912; 14 users; 7 articles (6 Published, 1 Draft); 10 assets;
 * changes CHG-0295..0311 (only CHG-0311 awaiting approval, owner Priya);
 * problems PRB-0038..0044.
 *
 * @internal
 */
final class ApiResourcesTest extends FeatureTestCase
{
    use ApiRequests;

    private string $admin;
    private string $agent;
    private string $requester;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin     = $this->token(1);
        $this->agent     = $this->token(2);
        $this->requester = $this->token(7);
    }

    // ------------------------------------------------------------ paging

    public function testListsArePaginatedWithTheDocumentedShape(): void
    {
        $total = $this->db->table('users')->countAllResults();
        $names = array_column($this->db->table('users')->select('name')->orderBy('name', 'ASC')->get()->getResultArray(), 'name');

        $result = $this->api($this->admin)->get('api/users', ['per_page' => 5, 'page' => 2]);

        $data = $this->assertPage($result, 2, 5, $total);
        $this->assertSame(['data', 'page', 'per_page', 'total'], array_keys($this->body($result)));
        $this->assertSame(array_slice($names, 5, 5), array_column($data, 'name'));
    }

    public function testPagingParametersAreClamped(): void
    {
        $total = $this->db->table('users')->countAllResults();

        $this->assertPage($this->api($this->admin)->get('api/users', ['per_page' => 1000]), 1, 100, $total);
        $this->assertPage($this->api($this->admin)->get('api/users', ['page' => 0, 'per_page' => -5]), 1, 1, $total);
        $this->assertPage($this->api($this->admin)->get('api/users', ['per_page' => '']), 1, 25, $total);
        $this->assertSame([], $this->assertPage($this->api($this->admin)->get('api/users', ['page' => 99]), 99, 25, $total));
    }

    // ------------------------------------------------------------- users

    public function testRequesterTokenOnlySeesItself(): void
    {
        $data = $this->assertPage($this->api($this->requester)->get('api/users'), 1, 25, 1);
        $this->assertSame(7, $data[0]['id']);
        $this->assertSame('jordan.whitfield@tickethub.co', $data[0]['email']);

        $this->assertApiError($this->api($this->requester)->get('api/users/1'), 404, 'User not found');
        $this->api($this->requester)->get('api/users/7')->assertStatus(200);
    }

    public function testRoleFilterIsValidated(): void
    {
        $this->assertApiError($this->api($this->agent)->get('api/users', ['role' => 'Wizard']), 422, 'role must be one of Administrator, Supervisor, Agent, Requester');

        $data = $this->assertPage($this->api($this->agent)->get('api/users', ['role' => 'Administrator']), 1, 25, 1);
        $this->assertSame('maya.ortiz@tickethub.co', $data[0]['email']);
    }

    public function testOnlyAnAdministratorCreatesUsersAndInputIsChecked(): void
    {
        $this->assertApiError($this->apiJson($this->agent)->post('api/users', ['name' => 'X', 'email' => 'x@example.org']), 403, 'Only an Administrator token can create users');
        $this->assertApiError($this->apiJson($this->requester)->post('api/users', ['name' => 'X', 'email' => 'x@example.org']), 403, 'Only an Administrator token can create users');
        $this->assertApiError($this->apiJson($this->admin)->post('api/users', ['name' => 'No Email']), 422, 'name and email are required');
        $this->assertApiError($this->apiJson($this->admin)->post('api/users', ['name' => 'Bad', 'email' => 'not-an-email']), 422, 'email is not a valid address');
        $this->assertApiError($this->apiJson($this->admin)->post('api/users', ['name' => 'Dup', 'email' => 'Jordan.Whitfield@tickethub.co']), 422, 'That email is already registered');

        $result = $this->apiJson($this->admin)->post('api/users', ['name' => 'Avery Contractor', 'email' => 'Avery@Example.org', 'role' => 'Administrator']);

        $result->assertStatus(201);
        $body = $this->body($result);
        $this->assertSame('avery@example.org', $body['email']);
        $this->assertSame('Requester', $body['role'], 'the API only ever creates requesters');
        $row = $this->db->table('users')->where('id', $body['id'])->get()->getRowArray();
        $this->assertSame(1, (int) $row['must_change_password']);
    }

    public function testOnlyAdministratorsEditUsers(): void
    {
        // As in the web UI, where only Administrators edit people.
        $this->assertApiError($this->apiJson($this->requester)->patch('api/users/7', ['phone' => '1']), 403, 'Only an Administrator token can update users');
        $this->assertApiError($this->apiJson($this->agent)->patch('api/users/7', ['phone' => '1']), 403, 'Only an Administrator token can update users');

        $ok = $this->apiJson($this->admin)->patch('api/users/7', ['phone' => '+1 416 555 0000', 'title' => 'Controller']);
        $ok->assertStatus(200);
        $this->assertSame(['+1 416 555 0000', 'Controller'], [$this->body($ok)['phone'], $this->body($ok)['title']]);

        $this->assertApiError($this->apiJson($this->agent)->patch('api/users/7', ['role' => 'Administrator']), 403, 'Only an Administrator token can update users');
        $this->assertApiError($this->apiJson($this->agent)->patch('api/users/3', ['title' => 'Boss']), 403, 'Only an Administrator token can update users');
        $this->assertSame('Requester', $this->userByEmail('jordan.whitfield@tickethub.co')['role']);
        $this->assertSame('Network Engineer', $this->userByEmail('priya.raman@tickethub.co')['title']);
    }

    public function testAdministratorCannotLockThemselvesOut(): void
    {
        $this->assertApiError($this->apiJson($this->admin)->patch('api/users/1', ['role' => 'Agent']), 422, 'You cannot demote your own account');
        $this->assertApiError($this->apiJson($this->admin)->patch('api/users/1', ['active' => false]), 422, 'You cannot deactivate your own account');
        $this->assertApiError($this->apiJson($this->admin)->patch('api/users/7', ['active' => 'maybe']), 422, 'active must be true or false');
        $this->assertApiError($this->apiJson($this->admin)->patch('api/users/7', []), 422, 'Nothing to change');
        $this->assertApiError($this->apiJson($this->admin)->patch('api/users/999', ['name' => 'Ghost']), 404, 'User not found');
    }

    public function testDeactivatingAUserThroughTheApiSignsThemOut(): void
    {
        $this->db->table('users')->where('id', 7)->update(['session_epoch' => 3]);

        $this->apiJson($this->admin)->patch('api/users/7', ['active' => false])->assertStatus(200);

        $row = $this->userByEmail('jordan.whitfield@tickethub.co');
        $this->assertSame(0, (int) $row['active']);
        $this->assertGreaterThan(3, (int) $row['session_epoch'], 'existing sessions are invalidated');
        // ...and the person's own API token stops working with them.
        $this->api($this->requester)->get('api/me')->assertStatus(403);
    }

    // ----------------------------------------------------- organizations

    public function testOrganizationsAreAgentReadAdminWrite(): void
    {
        $this->assertApiError($this->api($this->requester)->get('api/organizations'), 403, 'Only agents can list organizations');
        $this->assertApiError($this->apiJson($this->agent)->post('api/organizations', ['name' => 'Acme']), 403, 'Only an Administrator token can create organizations');
        $this->assertApiError($this->apiJson($this->admin)->post('api/organizations', ['domain' => 'acme.example']), 422, 'name is required');
        $this->assertApiError($this->apiJson($this->admin)->post('api/organizations', ['name' => 'Acme', 'domain' => 'not a domain']), 422, 'domain should look like example.com');

        $created = $this->apiJson($this->admin)->post('api/organizations', ['name' => 'TicketHub Inc', 'domain' => '@TicketHub.co', 'auto_assign' => true]);

        $created->assertStatus(201);
        $org = $this->body($created);
        $this->assertSame('tickethub.co', $org['domain']);
        // Requesters only: staff with a company address are not its customers.
        $users = $this->db->table('users')->where('role', 'Requester')->countAllResults();
        $this->assertSame($users, $org['auto_assigned'], 'every requester @tickethub.co joins');
        $this->assertSame($users, $org['members']);

        $this->assertApiError($this->apiJson($this->admin)->post('api/organizations', ['name' => 'TicketHub Inc']), 422, 'An organization with that name already exists');
        $this->assertPage($this->api($this->agent)->get('api/organizations'), 1, 25, 1);
    }

    public function testRequesterSeesOnlyTheirOwnOrganization(): void
    {
        $this->db->table('organizations')->insertBatch([
            ['name' => 'Finance Co', 'domain' => null, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')],
            ['name' => 'Other Co', 'domain' => null, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')],
        ]);
        $mine  = (int) $this->db->table('organizations')->where('name', 'Finance Co')->get()->getRow()->id;
        $other = (int) $this->db->table('organizations')->where('name', 'Other Co')->get()->getRow()->id;
        $this->db->table('users')->where('id', 7)->update(['org_id' => $mine]);

        $this->assertSame('Finance Co', $this->body($this->api($this->requester)->get('api/organizations/' . $mine))['name']);
        $this->assertApiError($this->api($this->requester)->get('api/organizations/' . $other), 404, 'Organization not found');
        $this->assertApiError($this->apiJson($this->requester)->patch('api/organizations/' . $mine, ['name' => 'Mine now']), 403, 'Only an Administrator token can update organizations');
    }

    // ---------------------------------------------------- knowledge base

    public function testRequesterOnlySeesPublishedArticles(): void
    {
        $published = $this->db->table('articles')->where('status', 'Published')->countAllResults();
        $draft     = (int) $this->db->table('articles')->where('status', 'Draft')->get()->getRow()->id;

        $data = $this->assertPage($this->api($this->requester)->get('api/kb/articles', ['status' => 'Draft']), 1, 25, $published);
        $this->assertSame(['Published'], array_values(array_unique(array_column($data, 'status'))));
        $this->assertArrayNotHasKey('body', $data[0], 'lists leave the body out');
        $this->assertApiError($this->api($this->requester)->get('api/kb/articles/' . $draft), 404, 'Article not found');

        $this->assertPage($this->api($this->agent)->get('api/kb/articles'), 1, 25, $published + 1);
        $this->assertPage($this->api($this->agent)->get('api/kb/articles', ['status' => 'Draft']), 1, 25, 1);
        $this->assertArrayHasKey('body', $this->body($this->api($this->agent)->get('api/kb/articles/' . $draft)));
    }

    public function testAgentsWriteArticlesAndBodiesAreSanitised(): void
    {
        $this->assertApiError($this->apiJson($this->requester)->post('api/kb/articles', ['title' => 'T', 'body' => 'B']), 403, 'Only agents can write articles');
        $this->assertApiError($this->apiJson($this->agent)->post('api/kb/articles', ['title' => 'Only a title']), 422, 'title and body are required');

        $plain = $this->body($this->apiJson($this->agent)->post('api/kb/articles', [
            'title' => 'Plain text', 'body' => "Line <script>alert(1)</script>\nSecond line", 'tags' => 'VPN, Remote ,vpn',
        ]));
        $this->assertSame('Draft', $plain['status'], 'new articles are drafts unless published explicitly');
        $this->assertSame(['vpn', 'remote'], $plain['tags']);
        $this->assertStringNotContainsString('<script>', $plain['body']);
        $this->assertStringContainsString('&lt;script&gt;', $plain['body']);

        $html = $this->body($this->apiJson($this->agent)->post('api/kb/articles', [
            'title' => 'Rich', 'body' => '<p>Hello <a href="javascript:alert(1)" onclick="x()">there</a></p><script>alert(2)</script>', 'status' => 'Published',
        ]));
        $this->assertSame('Published', $html['status']);
        $this->assertStringNotContainsStringIgnoringCase('<script', $html['body']);
        $this->assertStringNotContainsStringIgnoringCase('javascript:', $html['body']);
        $this->assertStringNotContainsStringIgnoringCase('onclick', $html['body']);
    }

    public function testArticleUpdatesAreValidated(): void
    {
        $id = (int) $this->db->table('articles')->where('status', 'Draft')->get()->getRow()->id;

        $this->assertApiError($this->apiJson($this->requester)->patch('api/kb/articles/' . $id, ['status' => 'Published']), 403, 'Only agents can edit articles');
        $this->assertApiError($this->apiJson($this->agent)->patch('api/kb/articles/' . $id, ['status' => 'Archived']), 422, 'status must be Draft or Published');
        $this->assertApiError($this->apiJson($this->agent)->patch('api/kb/articles/' . $id, ['title' => '  ']), 422, 'title cannot be empty');
        $this->assertApiError($this->apiJson($this->agent)->patch('api/kb/articles/' . $id, []), 422, 'Nothing to change');

        $this->apiJson($this->agent)->patch('api/kb/articles/' . $id, ['status' => 'Published'])->assertStatus(200);

        $this->api($this->requester)->get('api/kb/articles/' . $id)->assertStatus(200);
    }

    // ------------------------------------------------------------ assets

    public function testRequesterSeesOnlyAssetsAssignedToThem(): void
    {
        $data = $this->assertPage($this->api($this->requester)->get('api/assets'), 1, 25, 1);
        $this->assertSame('AST-0912', $data[0]['tag']);
        $this->assertSame(7, $data[0]['assigned_to']['id']);

        $camilles = (int) $this->db->table('assets')->where('tag', 'AST-0741')->get()->getRow()->id;
        $this->assertApiError($this->api($this->requester)->get('api/assets/' . $camilles), 404, 'Asset not found');
        $this->assertApiError($this->apiJson($this->requester)->post('api/assets', ['name' => 'Mine']), 403, 'Only agents can create assets');
        $this->assertApiError($this->apiJson($this->requester)->patch('api/assets/' . $data[0]['id'], ['name' => 'Mine']), 403, 'Only agents can edit assets');

        $this->assertPage($this->api($this->agent)->get('api/assets'), 1, 25, $this->db->table('assets')->countAllResults());
    }

    public function testAssetInputIsValidated(): void
    {
        $this->assertApiError($this->apiJson($this->agent)->post('api/assets', ['type' => 'Laptop']), 422, 'name is required');
        $this->assertStringStartsWith('type must be one of', $this->body($this->apiJson($this->agent)->post('api/assets', ['name' => 'Bread', 'type' => 'Toaster']))['error']);
        $this->assertStringStartsWith('status must be one of', $this->body($this->apiJson($this->agent)->post('api/assets', ['name' => 'Lost one', 'status' => 'Lost']))['error']);
        $this->assertApiError($this->apiJson($this->agent)->post('api/assets', ['name' => 'Ghost', 'user_id' => 999]), 422, 'user_id does not match a user');
        $this->assertApiError($this->apiJson($this->agent)->post('api/assets', ['name' => 'Later', 'warranty_until' => 'someday']), 422, 'warranty_until is not a date');
    }

    public function testAssigningAnAssetMovesItBetweenInUseAndInStock(): void
    {
        $created = $this->apiJson($this->agent)->post('api/assets', ['name' => 'Spare monitor', 'type' => 'Monitor', 'user_id' => 7]);

        $created->assertStatus(201);
        $asset = $this->body($created);
        $this->assertMatchesRegularExpression('/^AST-\d{4}$/', $asset['tag']);
        $this->assertSame('In use', $asset['status']);
        $this->assertSame(7, $asset['assigned_to']['id']);

        $back = $this->body($this->apiJson($this->agent)->patch('api/assets/' . $asset['id'], ['user_id' => null]));
        $this->assertSame('In stock', $back['status']);
        $this->assertNull($back['assigned_to']);
        $this->assertApiError($this->apiJson($this->agent)->patch('api/assets/' . $asset['id'], []), 422, 'Nothing to change');
    }

    // ----------------------------------------------------------- changes

    private function changeId(string $code): int
    {
        return (int) $this->db->table('changes')->where('code', $code)->get()->getRow()->id;
    }

    public function testChangesAreForAgentsOnly(): void
    {
        $this->assertApiError($this->api($this->requester)->get('api/changes'), 403, 'Only agents can list changes');
        $this->assertApiError($this->api($this->requester)->get('api/changes/' . $this->changeId('CHG-0311')), 403, 'Only agents can view changes');
        $this->assertApiError($this->apiJson($this->requester)->post('api/changes', ['title' => 'x']), 403, 'Only agents can raise changes');

        $this->assertPage($this->api($this->agent)->get('api/changes'), 1, 25, $this->db->table('changes')->countAllResults());
        $this->assertStringStartsWith('state must be one of', $this->body($this->api($this->agent)->get('api/changes', ['state' => 'Done']))['error']);
        $this->assertApiError($this->api($this->agent)->get('api/changes/9999'), 404, 'Change not found');
    }

    public function testAnAgentCannotApproveOrRejectAChange(): void
    {
        $id = $this->changeId('CHG-0311');

        $this->assertApiError($this->api($this->agent)->post('api/changes/' . $id . '/approve'), 403, 'Only supervisors and administrators can approve or reject changes');
        $this->assertApiError($this->api($this->agent)->post('api/changes/' . $id . '/reject'), 403, 'Only supervisors and administrators can approve or reject changes');
        $this->assertSame('Awaiting approval', $this->db->table('changes')->where('id', $id)->get()->getRow()->state);
    }

    public function testAdministratorApprovesOnceAndTheDecisionIsRecorded(): void
    {
        $id = $this->changeId('CHG-0311');

        $result = $this->api($this->admin)->post('api/changes/' . $id . '/approve');

        $result->assertStatus(200);
        $change = $this->body($result);
        $this->assertSame('Scheduled', $change['state']);
        $mine = array_values(array_filter($change['approvals'], static fn ($a) => ($a['by']['id'] ?? 0) === 1 && $a['status'] === 'Approved' && $a['decided_at'] !== null));
        $this->assertCount(1, $mine);
        $this->assertSame(1, $this->db->table('audit_log')->where('action', 'change.approved')->countAllResults());

        $this->assertApiError($this->api($this->admin)->post('api/changes/' . $id . '/reject'), 422, 'CHG-0311 is not awaiting approval');
    }

    public function testNobodyDecidesTheirOwnChangeButASupervisorCanReject(): void
    {
        $created = $this->apiJson($this->admin)->post('api/changes', ['title' => 'Rotate the VPN certificate', 'risk' => 'Extreme', 'type' => 'Emergency']);

        $created->assertStatus(201);
        $change = $this->body($created);
        $this->assertSame('CHG-0312', $change['code']);
        $this->assertSame('Awaiting approval', $change['state']);
        $this->assertSame('Low', $change['risk'], 'an unknown risk falls back to Low');
        $this->assertSame('Emergency', $change['type']);
        $this->assertSame(1, $change['owner']['id']);

        $this->assertApiError($this->api($this->admin)->post('api/changes/' . $change['id'] . '/approve'), 403, 'You cannot approve or reject your own change');

        $this->db->table('users')->where('id', 2)->update(['role' => 'Supervisor']);
        $rejected = $this->api($this->agent)->post('api/changes/' . $change['id'] . '/reject');
        $rejected->assertStatus(200);
        $this->assertSame('Rejected', $this->body($rejected)['state']);
    }

    public function testChangeInputIsValidated(): void
    {
        $this->assertApiError($this->apiJson($this->agent)->post('api/changes', ['risk' => 'Low']), 422, 'title is required');
        $this->assertApiError($this->apiJson($this->agent)->post('api/changes', ['title' => 'When?', 'window_at' => 'after lunch-ish']), 422, 'window_at is not a date');
    }

    // ---------------------------------------------------------- problems

    public function testProblemsAreForAgentsOnly(): void
    {
        $id = (int) $this->db->table('problems')->where('code', 'PRB-0044')->get()->getRow()->id;

        $this->assertApiError($this->api($this->requester)->get('api/problems'), 403, 'Only agents can list problems');
        $this->assertApiError($this->api($this->requester)->get('api/problems/' . $id), 403, 'Only agents can view problems');
        $this->assertApiError($this->apiJson($this->requester)->post('api/problems', ['title' => 'x']), 403, 'Only agents can raise problems');

        $this->assertPage($this->api($this->agent)->get('api/problems'), 1, 25, 3);
        $this->assertPage($this->api($this->agent)->get('api/problems', ['status' => 'Resolved']), 1, 25, 1);
        $this->assertStringStartsWith('status must be one of', $this->body($this->api($this->agent)->get('api/problems', ['status' => 'Gone']))['error']);
    }

    public function testProblemLinkedTicketsRespectTicketScope(): void
    {
        $id = (int) $this->db->table('problems')->where('code', 'PRB-0044')->get()->getRow()->id;
        // INC-2098 is group 2's: Devin (group 1) may know it exists but not see it.
        $this->db->table('tickets')->where('code', 'INC-2098')->update(['problem_id' => $id]);

        $asAgent = $this->body($this->api($this->agent)->get('api/problems/' . $id));
        $asAdmin = $this->body($this->api($this->admin)->get('api/problems/' . $id));

        $this->assertSame(1, $asAgent['linked_count']);
        $this->assertSame([], $asAgent['linked_tickets']);
        $this->assertSame(['INC-2098'], array_column($asAdmin['linked_tickets'], 'code'));
    }

    public function testRaisingAProblem(): void
    {
        $this->assertApiError($this->apiJson($this->agent)->post('api/problems', ['priority' => 'High']), 422, 'title is required');

        $created = $this->apiJson($this->agent)->post('api/problems', ['title' => 'Docks drop USB devices', 'priority' => 'Critical']);

        $created->assertStatus(201);
        $p = $this->body($created);
        $this->assertSame('PRB-0045', $p['code']);
        $this->assertSame('Under investigation', $p['status']);
        $this->assertSame('Medium', $p['priority'], 'an unknown priority falls back to Medium');
        $this->assertSame(2, $p['owner']['id']);
        $this->assertSame(1, $this->db->table('audit_log')->where('action', 'api.problem_created')->countAllResults());
    }
}
