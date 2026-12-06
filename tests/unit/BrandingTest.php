<?php

use App\Libraries\Branding;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Admin → Branding: colour maths and the contrast rule, the generated CSS,
 * the default mark's initials, and the image checks behind logo uploads.
 *
 * @internal
 */
final class BrandingTest extends CIUnitTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/th-brand-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    /* ------------------------------------------------------------- colour */

    public function testHexNormalisation(): void
    {
        $this->assertSame('#0E7C6B', Branding::normalizeHex('#0e7c6b'));
        $this->assertSame('#0E7C6B', Branding::normalizeHex(' 0E7C6B '));
        $this->assertSame('#AABBCC', Branding::normalizeHex('#abc'));
        foreach (['', 'red', '#12345g', '#1234', '#0E7C6B;}body{', 'rgb(0,0,0)', '#0E7C6B0'] as $bad) {
            $this->assertNull(Branding::normalizeHex($bad), $bad);
        }
    }

    public function testContrastMatchesWcag(): void
    {
        $this->assertEqualsWithDelta(21.0, Branding::contrast([255, 255, 255], [0, 0, 0]), 0.01);
        $this->assertEqualsWithDelta(1.0, Branding::contrast([14, 124, 107], [14, 124, 107]), 0.0001);
        // #767676 is the classic "just passes 4.5:1 on white" grey.
        $this->assertEqualsWithDelta(4.54, Branding::contrast([118, 118, 118], [255, 255, 255]), 0.01);
    }

    public function testDefaultTealKeepsWhiteButtonText(): void
    {
        $p = Branding::palette('#0E7C6B');
        $this->assertSame('white', $p['onBrandText']);
        $this->assertSame([14, 124, 107], $p['light']['brand']);
        $this->assertGreaterThanOrEqual(4.5, $p['ratios']['onBrand']);
    }

    public function testLightBrandGetsDarkButtonText(): void
    {
        // Passes 3:1 against the page but white text on it would be under 4.5:1.
        $this->assertNull(Branding::check('#3B82F6'));
        $p = Branding::palette('#3B82F6');
        $this->assertSame('dark', $p['onBrandText']);
        $this->assertGreaterThanOrEqual(4.5, Branding::contrast($p['light']['brand'], $p['light']['onBrand']));
    }

    public function testUnreadableColoursAreRefusedWithAReason(): void
    {
        foreach (['#FFD400', '#FFFFFF', '#F1F3F7', '#FF6600'] as $hex) {
            $why = Branding::check($hex);
            $this->assertNotNull($why, $hex . ' should be refused');
            $this->assertStringContainsString('3:1', $why);
        }
        $this->assertStringContainsString('hex colour', (string) Branding::check('teal'));
        $this->assertNull(Branding::check('#0E7C6B'));
        $this->assertNull(Branding::check('#000000'));
    }

    public function testEveryAcceptedColourStaysReadableInBothThemes(): void
    {
        $accepted = 0;
        for ($i = 0; $i < 400; $i++) {
            $hex = sprintf('#%06X', ($i * 2654435761) & 0xFFFFFF);
            if (Branding::check($hex) !== null) {
                continue;
            }
            $accepted++;
            $p = Branding::palette($hex);
            $this->assertGreaterThanOrEqual(3.0, $p['ratios']['page'], $hex);
            $this->assertGreaterThanOrEqual(4.5, $p['ratios']['onBrand'], $hex . ' button text');
            $this->assertGreaterThanOrEqual(4.5, $p['ratios']['darkPage'], $hex . ' dark theme');
            // Hover is a visible change that keeps the button text readable.
            $this->assertNotSame($p['light']['brand'], $p['light']['brand600'], $hex . ' hover');
            $this->assertGreaterThanOrEqual(4.5, Branding::contrast($p['light']['brand600'], $p['light']['onBrand']), $hex . ' hover text');
        }
        $this->assertGreaterThan(100, $accepted);
    }

    public function testCssOverridesTheBrandVariablesForEveryTheme(): void
    {
        $css = Branding::css('#1A237E');
        $this->assertStringContainsString(':root{--th-brand:26 35 126;', $css);
        $this->assertStringContainsString(':root[data-theme="dark"]{--th-brand:', $css);
        $this->assertStringContainsString('@media (prefers-color-scheme: dark){:root:not([data-theme="light"]){', $css);
        $this->assertStringContainsString('.th-inverse,.sidebar{--th-brand-100:', $css);
        $this->assertStringContainsString('.bg-brand.text-white{color:rgb(var(--th-on-brand))}', $css);
        $this->assertStringNotContainsString('<', $css);
        $this->assertSame('', Branding::css(null));
        $this->assertSame('', Branding::css('</style><script>'));
    }

    /* --------------------------------------------------------- name, text */

    public function testInitialsForTheDefaultMark(): void
    {
        $this->assertSame('TH', Branding::initials('TicketHub'));
        $this->assertSame('AI', Branding::initials('Acme IT'));
        $this->assertSame('AC', Branding::initials('acme'));
        $this->assertSame('ÜD', Branding::initials('ünïcode desk'));
        $this->assertSame('TH', Branding::initials('  '));
    }

    public function testCleanTextStripsControlCharactersAndCaps(): void
    {
        $this->assertSame('Acme IT Help', Branding::cleanText("  Acme\tIT\r\n Help\u{200B} ", 60));
        $this->assertSame('abcde', Branding::cleanText('abcdefgh', 5));
    }

    /* ------------------------------------------------------------- images */

    private function png(int $w = 64, int $h = 64): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 14, 124, 107));
        ob_start();
        imagepng($im);
        imagedestroy($im);

        return (string) ob_get_clean();
    }

    private function file(string $name, string $bytes): string
    {
        file_put_contents($this->dir . '/' . $name, $bytes);

        return $this->dir . '/' . $name;
    }

    public function testAcceptsPngJpegAndWebp(): void
    {
        $im = imagecreatetruecolor(48, 32);
        ob_start();
        imagejpeg($im);
        $jpeg = (string) ob_get_clean();
        ob_start();
        imagewebp($im);
        $webp = (string) ob_get_clean();
        imagedestroy($im);

        foreach ([['logo.png', $this->png(), 'png', 'image/png'], ['logo.jpg', $jpeg, 'jpg', 'image/jpeg'], ['logo.webp', $webp, 'webp', 'image/webp']] as [$n, $bytes, $ext, $mime]) {
            $r = Branding::prepareImage($this->file($n, $bytes));
            $this->assertTrue($r['ok'], $n . ': ' . ($r['error'] ?? ''));
            $this->assertSame($ext, $r['ext']);
            $this->assertSame($mime, $r['mime']);
            $this->assertNotFalse(getimagesizefromstring($r['bytes']));
        }
    }

    public function testRefusesSvg(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"><script>alert(1)</script><rect width="64" height="64"/></svg>';
        $r   = Branding::prepareImage($this->file('logo.svg', $svg));
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('SVG', $r['error']);
    }

    public function testRefusesAScriptNamedLikeAnImage(): void
    {
        $r = Branding::prepareImage($this->file('logo.png', "<?php system(\$_GET['c']); ?>\n<html><script>alert(1)</script></html>"));
        $this->assertFalse($r['ok']);
    }

    public function testRefusesOtherImageTypes(): void
    {
        $im = imagecreatetruecolor(32, 32);
        ob_start();
        imagegif($im);
        imagedestroy($im);
        $r = Branding::prepareImage($this->file('logo.png', (string) ob_get_clean()));
        $this->assertFalse($r['ok']);
    }

    public function testReEncodingDropsAppendedPayload(): void
    {
        $r = Branding::prepareImage($this->file('logo.png', $this->png() . '<?php echo "pwned"; ?><script>alert(1)</script>'));
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        $this->assertStringNotContainsString('<?php', $r['bytes']);
        $this->assertStringNotContainsString('<script', $r['bytes']);
    }

    public function testRefusesOversizedAndTinyImages(): void
    {
        $big = $this->file('big.png', $this->png() . str_repeat("\0", Branding::MAX_BYTES));
        $r   = Branding::prepareImage($big);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('512 KB', $r['error']);

        $r = Branding::prepareImage($this->file('tiny.png', $this->png(8, 8)));
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('too small', $r['error']);

        $this->assertFalse(Branding::prepareImage($this->dir . '/missing.png')['ok']);
        $this->assertFalse(Branding::prepareImage($this->file('empty.png', ''))['ok']);
    }

    public function testStoredNamesAreRandomAndTheOnlyOnesDeleted(): void
    {
        $this->assertMatchesRegularExpression(Branding::NAME_PATTERN, 'logo-' . str_repeat('a', 32) . '.png');
        foreach (['../.env', 'logo-x.png', 'logo-' . str_repeat('a', 32) . '.svg', 'logo-' . str_repeat('a', 32) . '.png/../../x'] as $bad) {
            $this->assertDoesNotMatchRegularExpression(Branding::NAME_PATTERN, $bad);
        }
        $this->assertSame('image/webp', Branding::mimeFor('favicon-' . str_repeat('b', 32) . '.webp'));
    }
}
