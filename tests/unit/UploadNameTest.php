<?php

use App\Libraries\UploadName;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Uploaded files' original names are sanitised before they are stored in an
 * attachment list (json_encode) or shown in a toast.
 *
 * @internal
 */
final class UploadNameTest extends CIUnitTestCase
{
    public function testOrdinaryNamesAreKept(): void
    {
        $this->assertSame('Screenshot 2026-12-01 (2).png', UploadName::clean('Screenshot 2026-12-01 (2).png'));
        $this->assertSame('résumé.pdf', UploadName::clean('résumé.pdf'));
        $this->assertSame('<!--<script>.txt', UploadName::clean('<!--<script>.txt'), 'markup is escaped where it is output, not here');
    }

    public function testInvalidUtf8NoLongerBreaksJsonEncode(): void
    {
        $name = UploadName::clean("bad\xFF\xFEname.png");
        $this->assertTrue(mb_check_encoding($name, 'UTF-8'));
        $this->assertNotFalse(json_encode([['n' => $name]]));
    }

    public function testControlCharactersAndPathsAreRemoved(): void
    {
        $this->assertSame('evilgnp.exe', UploadName::clean("evil\u{202E}gnp.exe"));
        $this->assertSame('ab.txt', UploadName::clean("a\r\n\0b.txt"));
        $this->assertSame('x.png', UploadName::clean('C:\\fakepath\\x.png'));
        $this->assertSame('passwd', UploadName::clean('../../etc/passwd'));
    }

    public function testEmptyAndLongNames(): void
    {
        $this->assertSame('file', UploadName::clean(''));
        $this->assertSame('abc.png', UploadName::clean("\x01\x02", 'abc.png'));
        $long = UploadName::clean(str_repeat('a', 500) . '.docx');
        $this->assertSame(UploadName::MAX, mb_strlen($long));
        $this->assertStringEndsWith('.docx', $long);
    }
}
