<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AssetsController;
use App\Libraries\Categories;
use App\Libraries\Mailer;
use App\Libraries\TicketIntake;
use App\Libraries\TicketTransitions;
use App\Libraries\TicketValues;
use App\Models\AssetModel;
use App\Models\TicketModel;
use Config\Services;
use InvalidArgumentException;
use Tests\Support\ApiRequests;
use Tests\Support\FeatureTestCase;

/**
 * App\Models\TicketModel and App\Models\AssetModel: the last check before a
 * ticket or asset row is written, and the paths that now write through them
 * (TicketIntake, TicketTransitions, the ticket page, the asset screens and
 * the asset API).
 *
 * Fixtures (TicketHubSeeder): Maya id 1 Administrator; Devin id 2 Agent;
 * Jordan id 7 Requester; INC-2097 is Jordan's; AST-0912 is held by Jordan.
 *
 * @internal
 */
final class TicketAssetModelsTest extends FeatureTestCase
{
    use ApiRequests;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('automations')->where('active', 1)->update(['active' => 0]);
    }

    protected function tearDown(): void
    {
        Services::resetSingle('mailer');
        Categories::flush();
        parent::tearDown();
    }

    private function ticket(string $code): array
    {
        $t = $this->db->table('tickets')->where('code', $code)->get()->getRowArray();
        $this->assertNotNull($t, 'Seeded ticket ' . $code . ' missing');

        return $t;
    }

    private function asset(string $tag): array
    {
        $a = $this->db->table('assets')->where('tag', $tag)->get()->getRowArray();
        $this->assertNotNull($a, 'Seeded asset ' . $tag . ' missing');

        return $a;
    }

    // ------------------------------------------------------------ TicketModel

    public function testTicketRulesTakeTheirListsFromTicketValues(): void
    {
        $rules = TicketModel::rules();

        $this->assertStringContainsString('in_list[' . implode(',', TicketValues::allowed('priority')) . ']', $rules['priority']['rules']);
        $this->assertStringContainsString('in_list[' . implode(',', TicketValues::allowed('type')) . ']', $rules['type']['rules']);
        $this->assertStringContainsString('in_list[' . implode(',', TicketValues::allowed('status')) . ']', $rules['status']['rules']);
        $this->assertStringContainsString('API', $rules['source']['rules'], 'the API files tickets as API');
    }

    public function testAnUpdateChecksOnlyTheFieldsItSets(): void
    {
        $model = new TicketModel();

        $this->assertTrue($model->validate(['priority' => 'High']));
        $this->assertFalse($model->validate(['priority' => 'Critical']));
        $this->assertSame('That is not a valid priority', $model->firstError());
        $this->assertFalse($model->validate(['type' => 'incident']), 'case matters: the column is an ENUM');
        $this->assertFalse($model->validate(['subject' => str_repeat('x', 256)]));
        $this->assertSame('Subject can be at most 255 characters', $model->firstError());
        $this->assertFalse($model->validate(['category' => str_repeat('c', 41)]));
        $this->assertFalse($model->validate(['source' => 'Fax']));
        $this->assertTrue($model->validate(['source' => 'API']));
        $this->assertTrue($model->validate(['agent_id' => null]), 'unassigning is allowed');
    }

    public function testADeactivatedCategoryCanStillBeStored(): void
    {
        // Templates and email follow-ups carry a category that may since have been
        // switched off: the model only asks for one that fits the column.
        $this->db->table('ticket_categories')->where('name', 'Printing')->update(['active' => 0]);
        Categories::flush();

        $this->assertTrue((new TicketModel())->validate(['category' => 'Printing']));
        $this->assertNotContains('Printing', TicketValues::allowed('category'));
        $this->assertContains('Printing', TicketValues::allowedFor('category', ['category' => 'Printing']), 'an edit may keep it');
        $this->assertNotContains('Printing', TicketValues::allowedFor('category', ['category' => 'Network']));
    }

    public function testInsertCheckedThrowsAndWritesNothing(): void
    {
        $before = $this->db->table('tickets')->countAllResults();

        try {
            (new TicketModel())->insertChecked(['code' => 'INC-9999', 'subject' => 'x', 'priority' => 'Critical']);
            $this->fail('expected the row to be refused');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('That is not a valid priority', $e->getMessage());
        }
        $this->assertSame($before, $this->db->table('tickets')->countAllResults());
    }

    public function testIntakeCutsAnOverlongSubjectToTheColumnInsteadOfRefusingIt(): void
    {
        $t = (new TicketIntake(1))->create([
            'subject' => str_repeat('é', 300), 'body' => 'Long subject', 'requester_id' => 7,
        ]);

        $row = $this->ticket($t['code']);
        $this->assertSame(str_repeat('é', TicketModel::SUBJECT_MAX), $row['subject']);
        $this->assertSame('Medium', $row['priority']);
    }

    public function testIntakeMailsThroughTheMailerService(): void
    {
        RecordingMailer::$sent = [];
        Services::injectMock('mailer', new RecordingMailer());

        $t = (new TicketIntake(1))->create(['subject' => 'Printer jam', 'body' => 'Again', 'requester_id' => 7, 'agent_id' => 2, 'group_id' => 1]);

        $this->assertSame([['Ticket created', $t['code']], ['Ticket assigned', $t['code']]], RecordingMailer::$sent);
    }

    public function testATransitionWithARefusedValueThrowsBeforeWritingAnything(): void
    {
        $t     = $this->ticket('INC-2097');
        $notes = $this->db->table('ticket_messages')->where('ticket_id', $t['id'])->countAllResults();
        $depth = $this->db->transDepth;

        try {
            (new TicketTransitions())->change($t, 'Open', 1, ['set' => ['priority' => 'Critical']]);
            $this->fail('expected the change to be refused');
        } catch (InvalidArgumentException) {
            // expected
        }

        $this->assertSame($depth, $this->db->transDepth, 'no transaction left open');
        $this->assertSame($t['status'], $this->ticket('INC-2097')['status']);
        $this->assertSame('Medium', $this->ticket('INC-2097')['priority']);
        $this->assertSame($notes, $this->db->table('ticket_messages')->where('ticket_id', $t['id'])->countAllResults());
    }

    public function testTicketPageEditsStillCheckTheirLists(): void
    {
        $session = $this->sessionFor(1);

        $this->postForm('app/tickets/INC-2097/update', ['field' => 'priority', 'value' => 'Critical'], $session)
            ->assertSessionHas('toast', ['msg' => 'That is not a valid priority', 'kind' => 'warn']);
        $this->assertSame('Medium', $this->ticket('INC-2097')['priority']);

        $this->postForm('app/tickets/INC-2097/update', ['field' => 'priority', 'value' => 'High'], $session);
        $this->assertSame('High', $this->ticket('INC-2097')['priority']);
    }

    public function testApiStatusThatIsNotAStringIsA422NotA500(): void
    {
        $token = $this->token(1);

        $this->assertApiError(
            $this->apiJson($token)->patch('api/tickets/INC-2097', ['status' => ['Open']]),
            422,
            'status must be one of New, Open, Pending, Resolved, Closed',
        );
    }

    // ------------------------------------------------------------- AssetModel

    public function testAssetRules(): void
    {
        $model = new AssetModel();

        $this->assertTrue($model->validate(['type' => 'Desktop']), 'every API type is accepted');
        $this->assertFalse($model->validate(['type' => 'Toaster']));
        $this->assertSame('That is not a valid asset type', $model->firstError());
        $this->assertFalse($model->validate(['status' => 'Lost']));
        $this->assertFalse($model->validate(['user_id' => 99999]));
        $this->assertSame('That person does not exist', $model->firstError());
        $this->assertTrue($model->validate(['user_id' => null]));
        $this->assertFalse($model->validate(['name' => str_repeat('n', 101)]));
        $this->assertFalse($model->validate(['warranty_until' => 'soon']));
        $this->assertSame(str_repeat('n', 100), AssetModel::fit('name', '  ' . str_repeat('n', 120)));
    }

    public function testCreatingAnAssetWithATypeOffTheListIsRefused(): void
    {
        $before = $this->db->table('assets')->countAllResults();

        $this->postForm('app/assets', ['name' => 'Mystery box', 'type' => 'Toaster'], $this->sessionFor(1))
            ->assertSessionHas('toast', ['msg' => 'That is not a valid asset type', 'kind' => 'warn']);

        $this->assertSame($before, $this->db->table('assets')->countAllResults());
    }

    public function testCreatingAnAssetCutsLongTextAndRefusesAnUnknownHolder(): void
    {
        $session = $this->sessionFor(1);

        $this->postForm('app/assets', ['name' => str_repeat('L', 150), 'type' => 'Laptop', 'model' => '', 'serial' => '', 'site' => 'Toronto HQ'], $session)
            ->assertRedirectTo('/app/assets');
        $row = $this->db->table('assets')->where('name', str_repeat('L', 100))->get()->getRowArray();
        $this->assertNotNull($row, 'the name is cut to the column, as the database used to');
        $this->assertSame('—', $row['model']);
        $this->assertSame('In stock', $row['status']);

        // Used to be a foreign-key error (500).
        $this->postForm('app/assets', ['name' => 'Ghost laptop', 'type' => 'Laptop', 'user_id' => '99999'], $session)
            ->assertSessionHas('toast', ['msg' => 'That person does not exist', 'kind' => 'warn']);
        $this->dontSeeInDatabase('assets', ['name' => 'Ghost laptop']);
    }

    public function testEditingAnAssetGoesThroughTheModel(): void
    {
        $a = $this->asset('AST-0912');

        $this->postForm('app/assets/' . $a['id'], ['name' => 'MBP-14 / JW', 'type' => 'Toaster', 'status' => 'In use', 'user_id' => '7'], $this->sessionFor(1))
            ->assertSessionHas('toast', ['msg' => 'That is not a valid asset type', 'kind' => 'warn']);
        $this->assertSame('Laptop', $this->asset('AST-0912')['type']);

        $this->postForm('app/assets/' . $a['id'], ['name' => 'MBP-14 / JW', 'type' => 'Laptop', 'status' => 'Needs repair', 'user_id' => '7', 'os' => ''], $this->sessionFor(1));
        $row = $this->asset('AST-0912');
        $this->assertSame(['MBP-14 / JW', 'Needs repair', '—'], [$row['name'], $row['status'], $row['os']]);
    }

    public function testAssetApiStillAnswersWithItsOwnMessages(): void
    {
        $token = $this->token(1);

        $this->assertApiError($this->apiJson($token)->post('api/assets', ['name' => 'X', 'type' => 'Toaster']), 422, 'type must be one of ' . implode(', ', AssetModel::TYPES));
        $this->assertApiError($this->apiJson($token)->post('api/assets', ['name' => 'X', 'user_id' => 99999]), 422, 'user_id does not match a user');

        $result = $this->apiJson($token)->post('api/assets', ['name' => 'Desk PC', 'type' => 'Desktop', 'model' => str_repeat('m', 150)]);
        $result->assertStatus(201);
        $created = $this->body($result);
        $this->assertSame('Desktop', $created['type']);
        $this->assertSame(100, mb_strlen($created['model']));
    }

    public function testCsvImportWritesThroughTheModel(): void
    {
        $fh = fopen('php://memory', 'r+b');
        fwrite($fh, "name,type,status,holder_email\nImported dock,Dock,In stock,\nMBP-14 / JW-0912,,Needs repair,\n");
        rewind($fh);

        $r = AssetsController::importCsv($fh);
        fclose($fh);

        $this->assertSame(['created' => 1, 'updated' => 1, 'skipped' => 0], array_intersect_key($r, ['created' => 0, 'updated' => 0, 'skipped' => 0]));
        $this->assertSame('Dock', $this->db->table('assets')->where('name', 'Imported dock')->get()->getRow()->type);
        $this->assertSame('Needs repair', $this->asset('AST-0912')['status']);
    }

    // ------------------------------------------------------------ bug fixes

    public function testATicketRaisedFromAnAssetUsesAnActiveCategory(): void
    {
        $a = $this->asset('AST-0912');
        $this->db->table('ticket_categories')->where('name', 'Hardware')->update(['active' => 0]);
        Categories::flush();

        $this->postForm('app/assets/' . $a['id'] . '/ticket', [], $this->sessionFor(1));

        $t = $this->db->table('tickets')->like('subject', 'Issue with ' . $a['name'])->get()->getRowArray();
        $this->assertNotNull($t);
        $this->assertSame(TicketValues::defaultCategory(), $t['category'], 'Hardware is switched off: the default category, as for a catalog request');
        $this->assertSame('Walk-up', $t['source']);
    }

    public function testATicketRaisedFromAnAssetIsFiledUnderHardwareWhileActive(): void
    {
        $a = $this->asset('AST-0912');

        $this->postForm('app/assets/' . $a['id'] . '/ticket', [], $this->sessionFor(1));

        $this->assertSame('Hardware', $this->db->table('tickets')->like('subject', 'Issue with ' . $a['name'])->get()->getRow()->category);
    }
}

/**
 * Records the templates sent through service('mailer') instead of mailing.
 */
final class RecordingMailer extends Mailer
{
    /**
     * @var list<array{0: string, 1: string}>
     */
    public static array $sent = [];

    public static function sendTemplate(string $trigger, array $ticket, array $requester, ?array $agent, array $extra = []): void
    {
        self::$sent[] = [$trigger, (string) ($ticket['code'] ?? '')];
    }
}
