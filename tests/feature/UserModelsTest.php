<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\OrganizationModel;
use App\Models\UserModel;
use Tests\Support\ApiRequests;
use Tests\Support\FeatureTestCase;

/**
 * App\Models\UserModel and OrganizationModel: what their validation refuses,
 * and that the forms and the API that write through them keep accepting what
 * they accepted before (long free text is cut to the column, as the database
 * did) while clearly invalid data is refused with a message.
 *
 * Fixtures: Maya id 1 Administrator, Jordan id 7 Requester.
 *
 * @internal
 */
final class UserModelsTest extends FeatureTestCase
{
    use ApiRequests;

    protected function setUp(): void
    {
        parent::setUp();
        // The messages are compared in English; an earlier test may have left the language service in French.
        service('language')->setLocale('en');
    }

    private function person(array $over = []): array
    {
        return $over + [
            'name' => 'Casey Example', 'email' => 'casey@example.org', 'password_hash' => 'x',
            'role' => 'Requester', 'active' => 1,
        ];
    }

    public function testUserValidation(): void
    {
        $model = new UserModel();

        $this->assertFalse($model->insert($this->person(['role' => 'Owner'])));
        $this->assertSame('Role must be one of: Administrator,Supervisor,Agent,Requester', $model->firstError());

        $this->assertFalse($model->insert($this->person(['email' => 'casey@' . str_repeat(str_repeat('d', 60) . '.', 3) . 'example.com'])));
        $this->assertSame('Email can be at most 150 characters', $model->firstError());

        $this->assertFalse($model->insert($this->person(['email' => 'not-an-address'])));
        $this->assertSame(lang('Admin.msg.users.invalidEmail'), $model->firstError());

        $this->assertFalse($model->insert($this->person(['name' => ''])));
        $this->assertSame('Name is required', $model->firstError());

        $id = $model->insert($this->person(['group_id' => null, 'org_id' => null]));
        $this->assertIsInt($id);
        $row = $model->find($id);
        $this->assertNotNull($row['created_at'], 'timestamps are set');
        $this->assertSame($row['created_at'], $row['updated_at']);

        // An update checks only what it changes.
        $this->assertTrue($model->update($id, ['phone' => '+1 555 0100']));
        $this->assertFalse($model->update($id, ['auth_provider' => 'kerberos']));
    }

    public function testFitCutsFreeTextButNeverTheEmail(): void
    {
        $row = UserModel::fit(['name' => str_repeat('n', 130), 'phone' => str_repeat('9', 50), 'email' => str_repeat('e', 160), 'dept' => null]);

        $this->assertSame(100, mb_strlen($row['name']));
        $this->assertSame(40, mb_strlen($row['phone']));
        $this->assertSame(160, strlen($row['email']));
        $this->assertNull($row['dept']);
    }

    public function testOrganizationValidation(): void
    {
        $model = new OrganizationModel();

        $this->assertFalse($model->insert(['name' => 'Acme', 'domain' => 'Not A Domain']));
        $this->assertSame(lang('Admin.msg.orgs.badDomain'), $model->firstError());

        $this->assertFalse($model->insert(['name' => 'Acme', 'domain' => str_repeat('a', 190) . '.com']));
        $this->assertSame('Domain can be at most 190 characters', $model->firstError());

        $this->assertFalse($model->insert(['name' => '']));

        $id = $model->insert(['name' => 'Acme', 'domain' => 'acme.example', 'share_tickets' => 0]);
        $this->assertIsInt($id);
        $this->assertNotNull($model->find($id)['created_at']);
    }

    public function testAdminFormsStillAcceptALongNameAndCutIt(): void
    {
        $this->postForm('app/admin/people', ['name' => str_repeat('Long ', 40), 'email' => 'long.name@example.org'], $this->sessionFor(1))
            ->assertRedirectTo('/app/admin/people');

        $u = $this->userByEmail('long.name@example.org');
        $this->assertSame(100, mb_strlen($u['name']));
        $this->assertSame('Requester', $u['role']);
        $this->assertSame(1, (int) $u['must_change_password']);
    }

    public function testAdminFormsRefuseATakenAddressInAnyCase(): void
    {
        $before = $this->db->table('users')->countAllResults();

        $this->postForm('app/admin/agents', ['name' => 'Copy', 'email' => 'Jordan.Whitfield@TicketHub.co', 'role' => 'Agent'], $this->sessionFor(1))
            ->assertSessionHas('toast', ['msg' => lang('Admin.msg.users.emailTaken'), 'kind' => 'warn']);

        $this->assertSame($before, $this->db->table('users')->countAllResults());
    }

    public function testAdminOrganizationsAreWrittenThroughTheModel(): void
    {
        $this->postForm('app/admin/orgs', ['name' => 'Initech', 'domain' => '@Initech.example', 'share_tickets' => '1'], $this->sessionFor(1))
            ->assertRedirectTo('/app/admin/orgs');

        $org = $this->db->table('organizations')->where('name', 'Initech')->get()->getRowArray();
        $this->assertSame('initech.example', $org['domain']);
        $this->assertSame(1, (int) $org['share_tickets']);
        $this->assertNotNull($org['created_at']);

        $this->postForm('app/admin/orgs', ['name' => 'Other', 'domain' => str_repeat('a', 190) . '.com'], $this->sessionFor(1))
            ->assertSessionHas('toast', ['msg' => 'Domain can be at most 190 characters', 'kind' => 'warn']);
        $this->assertSame(0, $this->db->table('organizations')->where('name', 'Other')->countAllResults());
    }

    public function testApiRefusesAnAddressTooLongForTheColumnInsteadOfCuttingIt(): void
    {
        $admin = $this->token(1);

        $this->assertApiError(
            $this->apiJson($admin)->post('api/users', ['name' => 'Long', 'email' => 'casey@' . str_repeat(str_repeat('d', 60) . '.', 3) . 'example.com']),
            422,
            'Email can be at most 150 characters',
        );
    }

    public function testApiEmailChangeChecksOtherAccountsOnly(): void
    {
        $admin = $this->token(1);

        $this->assertApiError(
            $this->apiJson($admin)->patch('api/users/3', ['email' => 'Jordan.Whitfield@tickethub.co']),
            422,
            'That email is already registered',
        );
        // Its own address (any case) is not "taken".
        $this->apiJson($admin)->patch('api/users/7', ['email' => 'Jordan.Whitfield@tickethub.co'])->assertStatus(200);
    }
}
