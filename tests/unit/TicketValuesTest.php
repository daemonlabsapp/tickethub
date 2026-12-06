<?php

use App\Libraries\TicketIntake;
use App\Libraries\TicketValues;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * New-ticket value checks (priority, type, category, source) and the note
 * left when inbound email attachments are refused.
 *
 * @internal
 */
final class TicketValuesTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        helper('tickethub');
    }

    public function testOmittedFieldsGetTheDefaults(): void
    {
        [$values, $bad] = TicketValues::resolve(['priority' => '', 'type' => null]);

        $this->assertNull($bad);
        $this->assertSame(['priority' => 'Medium', 'type' => 'Incident', 'category' => 'Software', 'source' => 'Portal'], $values);
    }

    public function testValuesOnTheListsPass(): void
    {
        [$values, $bad] = TicketValues::resolve(['priority' => 'Urgent', 'type' => 'Service request', 'category' => 'Network', 'source' => 'Walk-up']);

        $this->assertNull($bad);
        $this->assertSame('Service request', $values['type']);
        $this->assertSame('Walk-up', $values['source']);
    }

    public function testFirstValueOffItsListIsReported(): void
    {
        $this->assertSame('priority', TicketValues::resolve(['priority' => 'Critical'])[1]);
        $this->assertSame('type', TicketValues::resolve(['type' => 'incident'])[1], 'case matters: the column is an ENUM');
        $this->assertSame('category', TicketValues::resolve(['category' => '<b>x</b>'])[1]);
        $this->assertSame('source', TicketValues::resolve(['source' => 'API'])[1]);
        $this->assertSame('priority', TicketValues::resolve(['priority' => ['High']])[1], 'non-strings are rejected');
        // Only the fields asked for are checked (the API sets its own source).
        $this->assertNull(TicketValues::resolve(['source' => 'Fax'], ['priority', 'type', 'category'])[1]);
    }

    public function testMessageListsTheAllowedValues(): void
    {
        $this->assertSame('priority must be one of Urgent, High, Medium, Low', TicketValues::message('priority'));
    }

    public function testRefusedAttachmentNote(): void
    {
        $this->assertSame('', TicketIntake::refusedAttachmentsNote([]));
        $this->assertSame(
            "1 attachment wasn't kept: setup.exe (file type not allowed)",
            TicketIntake::refusedAttachmentsNote([['name' => 'setup.exe', 'reason' => 'file type not allowed']]),
        );

        $many = [];

        for ($i = 1; $i <= 7; $i++) {
            $many[] = ['name' => "f{$i}.exe", 'reason' => 'file type not allowed'];
        }
        $note = TicketIntake::refusedAttachmentsNote($many);
        $this->assertStringStartsWith("7 attachments weren't kept: f1.exe (file type not allowed), ", $note);
        $this->assertStringEndsWith('f5.exe (file type not allowed) and 2 more', $note);
        $this->assertStringNotContainsString('f6.exe', $note);
    }

    public function testRefusedAttachmentNamesAreFlattenedAndShortened(): void
    {
        $note = TicketIntake::refusedAttachmentsNote([
            ['name' => "evil\r\nname\x07.exe", 'reason' => 'file type not allowed'],
            ['name' => str_repeat('a', 200) . '.iso', 'reason' => 'larger than 10 MB'],
            ['name' => "\xff\xfe bad.bin", 'reason' => 'file type not allowed'],
            ['name' => '   ', 'reason' => 'could not be read'],
        ]);

        $this->assertStringContainsString('evil name .exe (file type not allowed)', $note);
        $this->assertStringContainsString(str_repeat('a', 79) . '… (larger than 10 MB)', $note);
        $this->assertStringContainsString('bad.bin (file type not allowed)', $note);
        $this->assertStringContainsString('(unnamed) (could not be read)', $note);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F]/', $note);
    }
}
