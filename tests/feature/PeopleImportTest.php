<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Test\TestResponse;
use Tests\Support\FeatureTestCase;

/**
 * Admin → Import people: preview writes nothing, import applies exactly the
 * preview, existing people are skipped unless "update existing" is ticked (and
 * even then keep their role and password), organizations match by name.
 *
 * Fixtures (TicketHubSeeder): Maya id 1 Administrator, Priya id 3 Agent,
 * Jordan id 7 Requester. No organizations are seeded.
 *
 * @internal
 */
final class PeopleImportTest extends FeatureTestCase
{
    private const ADMIN = 1;

    protected function tearDown(): void
    {
        // A test that stops after the preview leaves its staged file behind.
        $id = $_SESSION['people_import'] ?? null;
        if (is_string($id) && preg_match('/^[a-f0-9]{32}$/', $id)) {
            @unlink(WRITEPATH . 'uploads/imports/people-' . $id . '.json');
        }
        parent::tearDown();
    }

    /**
     * POST the preview as pasted CSV; returns the session (with the staged import id) for the next step.
     */
    private function preview(string $csv, array $options = []): array
    {
        $result = $this->postForm('app/admin/import/preview', ['csv_text' => $csv] + $options, $this->sessionFor(self::ADMIN));
        $result->assertRedirectTo('/app/admin/import');
        $id = $_SESSION['people_import'] ?? null;
        $this->assertIsString($id, 'Preview did not stage the import: ' . json_encode($_SESSION['toast'] ?? null));

        return $this->sessionFor(self::ADMIN) + ['people_import' => $id];
    }

    private function runImport(array $session): TestResponse
    {
        return $this->postForm('app/admin/import/run', [], $session);
    }

    private function toast(): string
    {
        return (string) ($_SESSION['toast']['msg'] ?? '');
    }

    private function user(string $email): ?array
    {
        return $this->db->table('users')->where('email', $email)->get()->getRowArray();
    }

    private function org(string $name): int
    {
        $this->db->table('organizations')->insert(['name' => $name, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);

        return (int) $this->db->insertID();
    }

    public function testPreviewWritesNothingThenImportCreatesWhatItShowed(): void
    {
        $acme   = $this->org('Acme');
        $before = $this->db->table('users')->countAllResults();
        $csv    = "Email;Name;Role;Organization;Department;Badge\n"
            . "alex.morgan@example.com;Alex Morgan;;acme;Finance;17\n"
            . "sam.lee@example.com;Sam Lee;Agent;;;18\n"
            . "jordan.whitfield@tickethub.co;Jordan Renamed;;;;\n"
            . "boss@example.com;The Boss;Administrator;;;\n"
            . "pat@example.com;Pat;;Initech;;\n";

        $session = $this->preview($csv);
        $this->assertSame($before, $this->db->table('users')->countAllResults(), 'the preview must not write');

        $page = $this->withSession($session)->get('app/admin/import');
        $page->assertOK();
        $page->assertSee('alex.morgan@example.com');
        $page->assertSee('Administrators cannot be imported');
        $page->assertSee('Unknown organization');
        $page->assertSee('Badge');
        $page->assertSee('Import 2 people');

        $this->runImport($session)->assertRedirectTo('/app/admin/people');
        $this->assertStringContainsString('2 created, 0 updated, 1 skipped, 2 not imported', $this->toast());

        $alex = $this->user('alex.morgan@example.com');
        $this->assertNotNull($alex);
        $this->assertSame('Requester', $alex['role']);
        $this->assertSame('Alex Morgan', $alex['name']);
        $this->assertSame('Finance', $alex['dept']);
        $this->assertSame('Employee', $alex['title']);
        $this->assertSame($acme, (int) $alex['org_id']);
        $this->assertSame(1, (int) $alex['must_change_password']);
        $this->assertSame(1, (int) $alex['active']);
        $this->assertFalse(password_verify('password', $alex['password_hash']));

        $this->assertSame('Agent', $this->user('sam.lee@example.com')['role']);
        $this->assertNull($this->user('boss@example.com'));
        $this->assertNull($this->user('pat@example.com'));
        $this->assertSame('Jordan Whitfield', $this->user('jordan.whitfield@tickethub.co')['name'], 'skipped without the option');
        $this->assertSame(0, $this->db->table('organizations')->where('name', 'Initech')->countAllResults());
        $this->assertSame($before + 2, $this->db->table('users')->countAllResults());

        $audit = $this->db->table('audit_log')->where('action', 'admin.people_imported')->get()->getResultArray();
        $this->assertCount(1, $audit, 'one summary entry');
        $this->assertStringContainsString('2 created', $audit[0]['detail']);

        // The staged preview is gone: importing again does nothing.
        $this->assertArrayNotHasKey('people_import', $_SESSION);
        $this->runImport($session)->assertRedirectTo('/app/admin/import');
        $this->assertStringContainsString('expired', $this->toast());
        $this->assertSame($before + 2, $this->db->table('users')->countAllResults());
    }

    public function testUpdateExistingKeepsRoleAndPassword(): void
    {
        $globex = $this->org('Globex');
        $jordan = $this->user('jordan.whitfield@tickethub.co');
        $priya  = $this->user('priya.raman@tickethub.co');
        $csv    = "email,name,role,title,site,organization\n"
            . "JORDAN.WHITFIELD@tickethub.co,Jordan W,Supervisor,,Remote,globex\n"
            . "priya.raman@tickethub.co,Priya R,Requester,,,\n";

        $session = $this->preview($csv, ['update_existing' => '1']);
        $this->runImport($session)->assertRedirectTo('/app/admin/people');
        $this->assertStringContainsString('0 created, 2 updated', $this->toast());

        $j = $this->user('jordan.whitfield@tickethub.co');
        $this->assertSame('Jordan W', $j['name']);
        $this->assertSame('Remote', $j['site']);
        $this->assertSame($jordan['title'], $j['title'], 'blank cell keeps the value');
        $this->assertSame($jordan['dept'], $j['dept']);
        $this->assertSame('Requester', $j['role'], 'import never changes a role');
        $this->assertSame($jordan['password_hash'], $j['password_hash']);
        $this->assertSame($globex, (int) $j['org_id']);

        $p = $this->user('priya.raman@tickethub.co');
        $this->assertSame('Priya R', $p['name']);
        $this->assertSame('Agent', $p['role']);
        $this->assertSame($priya['password_hash'], $p['password_hash']);
    }

    public function testCreateMissingOrganizations(): void
    {
        $csv = "email,name,organization\n"
            . "a@example.com,A,Initech\n"
            . "b@example.com,B,INITECH\n";

        $this->runImport($this->preview($csv, ['create_orgs' => '1']))->assertRedirectTo('/app/admin/people');

        $orgs = $this->db->table('organizations')->get()->getResultArray();
        $this->assertCount(1, $orgs);
        $this->assertSame('Initech', $orgs[0]['name']);
        $this->assertSame((int) $orgs[0]['id'], (int) $this->user('a@example.com')['org_id']);
        $this->assertSame((int) $orgs[0]['id'], (int) $this->user('b@example.com')['org_id']);
    }

    public function testImportRefusesWhenThingsChangedSinceThePreview(): void
    {
        $session = $this->preview("email,name\nlate@example.com,Late Comer\n");

        // Someone adds the same person by hand between preview and import.
        $this->db->table('users')->insert([
            'name'  => 'Added By Hand', 'email' => 'late@example.com', 'password_hash' => 'x', 'role' => 'Requester',
            'color' => 'ink', 'active' => 1, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->runImport($session)->assertRedirectTo('/app/admin/import');
        $this->assertStringContainsString('changed since the preview', $this->toast());
        $this->assertSame('Added By Hand', $this->user('late@example.com')['name']);
        $this->assertSame(0, $this->db->table('audit_log')->where('action', 'admin.people_imported')->countAllResults());

        // The refreshed preview now says "skip", and importing it changes nothing.
        $this->runImport($session)->assertRedirectTo('/app/admin/import');
        $this->assertStringContainsString('Nothing to import', $this->toast());
    }

    public function testParseErrorsStageNothing(): void
    {
        $this->postForm('app/admin/import/preview', ['csv_text' => "name,role\nAlex,Agent\n"], $this->sessionFor(self::ADMIN))
            ->assertRedirectTo('/app/admin/import');

        $this->assertStringContainsString('"email" column', $this->toast());
        $this->assertArrayNotHasKey('people_import', $_SESSION);
    }

    public function testCancelDiscardsThePreview(): void
    {
        $session = $this->preview("email,name\nalex@example.com,Alex\n");
        $path    = WRITEPATH . 'uploads/imports/people-' . $session['people_import'] . '.json';
        $this->assertFileExists($path);

        $this->postForm('app/admin/import/cancel', [], $session)->assertRedirectTo('/app/admin/import');
        $this->assertFileDoesNotExist($path);
        $this->assertNull($this->user('alex@example.com'));
    }

    public function testOnlyAdministratorsCanImport(): void
    {
        $this->postForm('app/admin/import/preview', ['csv_text' => "email,name\nx@example.com,X\n"], $this->sessionFor(3))
            ->assertRedirectTo('/app/dashboard');
        $this->assertArrayNotHasKey('people_import', $_SESSION);
    }

    public function testTemplateDownload(): void
    {
        $result = $this->withSession($this->sessionFor(self::ADMIN))->get('app/admin/import/template');
        $result->assertOK();
        $this->assertStringStartsWith('text/csv', $result->response()->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('attachment', $result->response()->getHeaderLine('Content-Disposition'));
        $this->assertStringContainsString('email,name,role,organization,phone,title,department,site', $result->response()->getBody());
    }
}
