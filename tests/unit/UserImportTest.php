<?php

use App\Libraries\UserImport;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * CSV parsing, validation and planning for the bulk people import. Pure: the
 * lookups of existing people and organizations are stubbed.
 *
 * @internal
 */
final class UserImportTest extends CIUnitTestCase
{
    /**
     * @return array<string, string> row number => first error, for rows with errors
     */
    private static function errors(array $parsed): array
    {
        $out = [];

        foreach ($parsed['rows'] as $r) {
            if ($r['errors']) {
                $out[$r['row']] = implode(' | ', $r['errors']);
            }
        }

        return $out;
    }

    private static function plan(array $parsed, array $existing = [], ?array $orgs = [], array $options = [], array $taken = []): array
    {
        return UserImport::plan(
            $parsed['rows'],
            static fn (string $e): ?array => $existing[$e] ?? null,
            static fn (string $e): bool => isset($existing[$e]) || in_array($e, $taken, true),
            $orgs,
            $options,
        );
    }

    private static function byRow(array $plan): array
    {
        $out = [];

        foreach ($plan['rows'] as $p) {
            $out[$p['row']] = $p;
        }

        return $out;
    }

    // ------------------------------------------------------------- parsing

    public function testPlainCommaFile(): void
    {
        $p = UserImport::parse("email,name,role\nalex@example.com,Alex Morgan,Agent\nsam@example.com,Sam Lee,\n");

        $this->assertNull($p['error']);
        $this->assertSame(',', $p['separator']);
        $this->assertSame(['email', 'name', 'role'], $p['columns']);
        $this->assertCount(2, $p['rows']);
        $this->assertSame(2, $p['rows'][0]['row']);
        $this->assertSame('Agent', $p['rows'][0]['values']['role']);
        $this->assertSame('Requester', $p['rows'][1]['values']['role'], 'blank role defaults to Requester');
        $this->assertFalse($p['rows'][1]['role_given']);
        $this->assertSame('', $p['rows'][0]['values']['site'], 'absent columns are blank');
    }

    public function testBomIsStripped(): void
    {
        $p = UserImport::parse("\xEF\xBB\xBFEmail,Name\r\nalex@example.com,Alex\r\n");

        $this->assertNull($p['error']);
        $this->assertSame(['email', 'name'], $p['columns'], 'the BOM must not stick to the first header');
        $this->assertSame('alex@example.com', $p['rows'][0]['values']['email']);
    }

    public function testSemicolonSeparatedWithCommasInValues(): void
    {
        $p = UserImport::parse("email;name;title\nalex@example.com;Morgan, Alex;Head, Finance\n");

        $this->assertNull($p['error']);
        $this->assertSame(';', $p['separator']);
        $this->assertSame('Morgan, Alex', $p['rows'][0]['values']['name']);
        $this->assertSame('Head, Finance', $p['rows'][0]['values']['title']);
    }

    public function testQuotedFieldsWithCommasQuotesAndNewlines(): void
    {
        $csv = "email,name,title,site\n"
            . "alex@example.com,\"Morgan, Alex\",\"Lead \"\"Ops\"\"\",\"Building 4\nFloor 2\"\n"
            . "sam@example.com,Sam,Analyst,HQ\n";
        $p = UserImport::parse($csv);

        $this->assertNull($p['error']);
        $this->assertCount(2, $p['rows']);
        $this->assertSame('Morgan, Alex', $p['rows'][0]['values']['name']);
        $this->assertSame('Lead "Ops"', $p['rows'][0]['values']['title']);
        $this->assertSame('Building 4 Floor 2', $p['rows'][0]['values']['site'], 'embedded newlines collapse to a space');
        $this->assertSame(3, $p['rows'][1]['row'], 'row numbers count records, as a spreadsheet does');
    }

    public function testBackslashIsNotAnEscapeCharacter(): void
    {
        $p = UserImport::parse("email,name\nalex@example.com,\"C:\\\\Users\\\\\"\n");

        $this->assertNull($p['error']);
        $this->assertSame('C:\\\\Users\\\\', $p['rows'][0]['values']['name']);
    }

    public function testHeadersMatchInAnyCaseAndOrderAndUnknownOnesAreListed(): void
    {
        $p = UserImport::parse("Department,EMAIL,Employee ID,Organisation,Full Name\nFinance,alex@example.com,42,Acme,Alex\n");

        $this->assertNull($p['error']);
        $this->assertSame(['email', 'name', 'organization', 'department'], $p['columns']);
        $this->assertSame(['Employee ID'], $p['ignored']);
        $v = $p['rows'][0]['values'];
        $this->assertSame(['alex@example.com', 'Alex', 'Acme', 'Finance'], [$v['email'], $v['name'], $v['organization'], $v['department']]);
    }

    public function testMissingEmailColumnIsRefused(): void
    {
        $p = UserImport::parse("name,role\nAlex,Agent\n");

        $this->assertStringContainsString('"email" column', (string) $p['error']);
        $this->assertStringContainsString('name, role', (string) $p['error']);
        $this->assertSame([], $p['rows']);
    }

    public function testDuplicateHeaderIsRefused(): void
    {
        $this->assertStringContainsString('more than one "email"', (string) UserImport::parse("email,e-mail\na@example.com,b@example.com\n")['error']);
    }

    public function testEmptyFilesAndHeaderOnly(): void
    {
        $this->assertSame('The file is empty.', UserImport::parse('')['error']);
        $this->assertSame('The file is empty.', UserImport::parse("\xEF\xBB\xBF\n\n")['error']);
        $this->assertSame('There are no rows under the header.', UserImport::parse("email,name\n\n")['error']);
    }

    public function testBlankLinesAreSkipped(): void
    {
        $p = UserImport::parse("email,name\n\nalex@example.com,Alex\n,\n\nsam@example.com,Sam\n");

        $this->assertNull($p['error']);
        $this->assertSame([3, 6], array_column($p['rows'], 'row'));
    }

    public function testTooManyRows(): void
    {
        $ok = "email\n";

        for ($i = 1; $i <= UserImport::MAX_ROWS; $i++) {
            $ok .= 'user' . $i . "@example.com\n";
        }
        $this->assertNull(UserImport::parse($ok)['error']);
        $this->assertCount(UserImport::MAX_ROWS, UserImport::parse($ok)['rows']);

        $this->assertStringContainsString('more than 5,000 rows', (string) UserImport::parse($ok . "one.more@example.com\n")['error']);
    }

    public function testTooLarge(): void
    {
        $this->assertStringContainsString('2 MB', (string) UserImport::parse("email\n" . str_repeat('a', UserImport::MAX_BYTES))['error']);
    }

    public function testNonUtf8AndBinaryFilesAreRefused(): void
    {
        $this->assertStringContainsString('not UTF-8', (string) UserImport::parse("email,name\nalex@example.com,Ren\xE9e\n")['error']);
        $this->assertStringContainsString('UTF-16', (string) UserImport::parse("\xFF\xFEe\0m\0a\0i\0l\0")['error']);
        $this->assertStringContainsString('Excel workbook', (string) UserImport::parse("PK\x03\x04\x14\x00\x06\x00")['error']);
    }

    public function testValuesAreTrimmedCleanedAndCut(): void
    {
        $long = str_repeat('é', 150);
        $p    = UserImport::parse("email,name,phone,department\n  ALEX@Example.COM  ,\"  Alex \t  Morgan \",\u{202E}555,{$long}\n");
        $v    = $p['rows'][0]['values'];

        $this->assertSame('alex@example.com', $v['email']);
        $this->assertSame('Alex Morgan', $v['name']);
        $this->assertSame('555', $v['phone'], 'bidi override removed');
        $this->assertSame(60, mb_strlen($v['department']));
        $this->assertSame([], $p['rows'][0]['errors']);
    }

    public function testNameIsCutToTheColumnWidth(): void
    {
        $p = UserImport::parse("email,name\nalex@example.com," . str_repeat('x', 300) . "\n");

        $this->assertSame(100, mb_strlen($p['rows'][0]['values']['name']));
    }

    // ---------------------------------------------------------- validation

    public function testEmailSyntax(): void
    {
        $p = UserImport::parse("email,name\nnot-an-email,A\n,B\nok@example.com,C\n" . str_repeat('a', 145) . "@example.com,D\n");

        $this->assertSame([
            2 => 'Not a valid email address',
            3 => 'Email is missing',
            5 => 'Not a valid email address',
        ], self::errors($p));
    }

    public function testRoles(): void
    {
        $p = UserImport::parse("email,role\na@example.com,agent\nb@example.com,SUPERVISOR\nc@example.com,Manager\nd@example.com,Administrator\ne@example.com,admin\n");

        $this->assertSame('Agent', $p['rows'][0]['values']['role']);
        $this->assertSame('Supervisor', $p['rows'][1]['values']['role']);
        $errors = self::errors($p);
        $this->assertStringContainsString('Unknown role "Manager"', $errors[4]);
        $this->assertStringContainsString('Administrators cannot be imported', $errors[5]);
        $this->assertStringContainsString('Administrators cannot be imported', $errors[6]);
        $this->assertCount(3, $errors);
    }

    public function testDuplicateEmailsInTheFileAreErrorsOnEveryCopy(): void
    {
        $p = UserImport::parse("email,name\nalex@example.com,Alex\nsam@example.com,Sam\nALEX@example.com,Alex again\n");

        $errors = self::errors($p);
        $this->assertSame([2, 4], array_keys($errors));
        $this->assertStringContainsString('more than once in the file (rows 2, 4)', $errors[2]);
    }

    // ------------------------------------------------------------ planning

    public function testNewPeopleAreCreatedWithDefaults(): void
    {
        $plan = self::plan(UserImport::parse("email,name,role,title\nalex@example.com,Alex,,\nsam@example.com,Sam,Agent,\npat@example.com,Pat,,Buyer\n"));
        $rows = self::byRow($plan);

        $this->assertSame(['create' => 3, 'update' => 0, 'skip' => 0, 'error' => 0], $plan['counts']);
        $this->assertSame([
            'name' => 'Alex', 'email' => 'alex@example.com', 'role' => 'Requester', 'title' => 'Employee',
            'dept' => null, 'site' => null, 'phone' => null,
        ], $rows[2]['set']);
        $this->assertSame('Support Analyst', $rows[3]['set']['title']);
        $this->assertSame('Buyer', $rows[4]['set']['title']);
        $this->assertSame('New Requester', $rows[2]['reason']);
    }

    public function testNewPersonNeedsAName(): void
    {
        $rows = self::byRow(self::plan(UserImport::parse("email,name\nalex@example.com,\n")));

        $this->assertSame('error', $rows[2]['action']);
        $this->assertSame('A name is needed for a new person', $rows[2]['reason']);
    }

    public function testExistingPeopleAreSkippedByDefault(): void
    {
        $existing = ['jordan@example.com' => ['id' => 7, 'name' => 'Jordan', 'role' => 'Requester', 'title' => 'Analyst', 'dept' => null, 'site' => null, 'phone' => null, 'org_id' => null]];
        $rows     = self::byRow(self::plan(UserImport::parse("email,name\nJordan@example.com,Jordan W\n"), $existing));

        $this->assertSame('skip', $rows[2]['action']);
        $this->assertSame(7, $rows[2]['user_id']);
        $this->assertSame([], $rows[2]['set']);
        $this->assertStringContainsString('"Update existing people" is off', $rows[2]['reason']);
    }

    public function testUpdateExistingChangesOnlyFilledInProfileFields(): void
    {
        $existing = ['jordan@example.com' => ['id' => 7, 'name' => 'Jordan', 'role' => 'Requester', 'title' => 'Analyst', 'dept' => 'Finance', 'site' => 'HQ', 'phone' => '1', 'org_id' => 3]];
        $orgs     = ['acme' => ['id' => 3, 'name' => 'Acme'], 'globex' => ['id' => 4, 'name' => 'Globex']];
        $csv      = "email,name,role,title,department,site,phone,organization\n"
            . "jordan@example.com,Jordan W,Agent,,Finance,,2,ACME\n";
        $rows = self::byRow(self::plan(UserImport::parse($csv), $existing, $orgs, ['update_existing' => true]));

        $this->assertSame('update', $rows[2]['action']);
        $this->assertSame(['name' => 'Jordan W', 'phone' => '2'], $rows[2]['set'], 'blank cells keep values; role is never set');
        $this->assertNull($rows[2]['org'], 'same organization (any case) is not a change');
        $this->assertStringContainsString('Updates name, phone', $rows[2]['reason']);
        $this->assertStringContainsString('role stays Requester', $rows[2]['reason']);
    }

    public function testUpdateExistingWithNothingNewIsSkipped(): void
    {
        $existing = ['jordan@example.com' => ['id' => 7, 'name' => 'Jordan', 'role' => 'Agent', 'title' => 'Analyst', 'dept' => null, 'site' => null, 'phone' => null, 'org_id' => null]];
        $rows     = self::byRow(self::plan(UserImport::parse("email,name,title\njordan@example.com,Jordan,Analyst\n"), $existing, [], ['update_existing' => true]));

        $this->assertSame('skip', $rows[2]['action']);
        $this->assertSame('Already up to date', $rows[2]['reason']);
    }

    public function testUpdateMovesPersonToAnotherOrganization(): void
    {
        $existing = ['jordan@example.com' => ['id' => 7, 'name' => 'Jordan', 'role' => 'Requester', 'title' => null, 'dept' => null, 'site' => null, 'phone' => null, 'org_id' => 3]];
        $orgs     = ['acme' => ['id' => 3, 'name' => 'Acme'], 'globex' => ['id' => 4, 'name' => 'Globex']];
        $rows     = self::byRow(self::plan(UserImport::parse("email,organization\njordan@example.com,globex\n"), $existing, $orgs, ['update_existing' => true]));

        $this->assertSame('update', $rows[2]['action']);
        $this->assertSame('Globex', $rows[2]['org'], 'the stored spelling is used');
    }

    public function testUnknownOrganizationIsAnErrorUnlessCreatingThem(): void
    {
        $parsed = UserImport::parse("email,name,organization\na@example.com,A,Initech\nb@example.com,B,initech\nc@example.com,C,Acme\n");
        $orgs   = ['acme' => ['id' => 3, 'name' => 'Acme']];

        $off = self::byRow(self::plan($parsed, [], $orgs));
        $this->assertSame('error', $off[2]['action']);
        $this->assertStringContainsString('Unknown organization "Initech"', $off[2]['reason']);
        $this->assertSame('create', $off[4]['action']);
        $this->assertSame('Acme', $off[4]['org']);

        $on = self::plan($parsed, [], $orgs, ['create_orgs' => true]);
        $this->assertSame(['Initech'], $on['new_orgs'], 'one organization, whatever the case');
        $rows = self::byRow($on);
        $this->assertSame('Initech', $rows[3]['org']);
        $this->assertStringContainsString('(new organization)', $rows[2]['reason']);
        $this->assertSame(3, $on['counts']['create']);
    }

    public function testOrganizationsOnlyCreatedWhenARowUsesThem(): void
    {
        $plan = self::plan(UserImport::parse("email,name,organization\na@example.com,,Initech\n"), [], [], ['create_orgs' => true]);

        $this->assertSame('error', $plan['rows'][0]['action'], 'no name for a new person');
        $this->assertSame([], $plan['new_orgs']);
    }

    public function testOrganizationsTableMissing(): void
    {
        $rows = self::byRow(self::plan(UserImport::parse("email,name,organization\na@example.com,A,Acme\nb@example.com,B,\n"), [], null));

        $this->assertSame('error', $rows[2]['action']);
        $this->assertStringContainsString('not set up', $rows[2]['reason']);
        $this->assertSame('create', $rows[3]['action']);
    }

    public function testLookAlikeAddressIsAnError(): void
    {
        $rows = self::byRow(self::plan(UserImport::parse("email,name\nmaya@example.com,Maya\n"), [], [], [], ['maya@example.com']));

        $this->assertSame('error', $rows[2]['action']);
        $this->assertStringContainsString('only by accents', $rows[2]['reason']);
    }

    public function testRowErrorsCarryNoWrites(): void
    {
        $plan = self::plan(UserImport::parse("email,name,role\na@example.com,A,Administrator\n"));

        $this->assertSame(['create' => 0, 'update' => 0, 'skip' => 0, 'error' => 1], $plan['counts']);
        $this->assertSame([], $plan['rows'][0]['set']);
        $this->assertNull($plan['rows'][0]['org']);
    }

    public function testSignatureChangesWhenTheOutcomeChanges(): void
    {
        $parsed = UserImport::parse("email,name\nalex@example.com,Alex\n");
        $before = self::plan($parsed);
        $same   = self::plan($parsed);
        $after  = self::plan($parsed, ['alex@example.com' => ['id' => 9, 'name' => 'Alex', 'role' => 'Requester', 'org_id' => null]]);

        $this->assertSame(UserImport::signature($before), UserImport::signature($same));
        $this->assertNotSame(UserImport::signature($before), UserImport::signature($after));
    }

    public function testTemplateParsesCleanly(): void
    {
        $tpl = UserImport::template();
        $this->assertStringStartsWith("\xEF\xBB\xBF" . implode(',', UserImport::FIELDS) . "\r\n", $tpl);

        $p = UserImport::parse($tpl);
        $this->assertNull($p['error']);
        $this->assertSame(UserImport::FIELDS, $p['columns']);
        $this->assertCount(1, $p['rows']);
        $this->assertSame([], $p['rows'][0]['errors']);
    }
}
