<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\Branding;
use App\Libraries\Settings;
use Tests\Support\FeatureTestCase;

/**
 * Admin → Branding: saving the name and colour, the contrast refusal, logo
 * uploads (valid, SVG, disguised script) and the public image route.
 *
 * @internal
 */
final class BrandingAdminTest extends FeatureTestCase
{
    private const ADMIN_ID = 1;

    /**
     * Files in writable/uploads/branding before the test, so tearDown removes only ours.
     */
    private array $before = [];

    private string $tmp = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->before = glob(Branding::dir() . '/*') ?: [];
        $this->tmp    = sys_get_temp_dir() . '/th-brand-feature-' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        if ($this->tmp !== '') { // empty when setUp skipped the test (no test database)
            service('superglobals')->setFilesArray([]);

            foreach (array_diff(glob(Branding::dir() . '/*') ?: [], $this->before) as $f) {
                @unlink($f);
            }
            array_map('unlink', glob($this->tmp . '/*') ?: []);
            @rmdir($this->tmp);
        }
        parent::tearDown();
    }

    private function admin(): array
    {
        return $this->sessionFor(self::ADMIN_ID);
    }

    private function png(): string
    {
        $im = imagecreatetruecolor(64, 64);
        imagefill($im, 0, 0, imagecolorallocate($im, 26, 35, 126));
        ob_start();
        imagepng($im);
        imagedestroy($im);

        return (string) ob_get_clean();
    }

    /**
     * Pretend the browser sent $bytes as field $field, named $name with the given type.
     */
    private function attach(string $field, string $name, string $type, string $bytes): void
    {
        $path = $this->tmp . '/' . bin2hex(random_bytes(6));
        file_put_contents($path, $bytes);
        service('superglobals')->setFilesArray([
            $field => ['name' => $name, 'type' => $type, 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)],
        ]);
    }

    private function setting(string $key): string
    {
        Settings::flush();

        return Settings::get($key);
    }

    public function testSavingNameWordingAndColourBrandsTheSignInPage(): void
    {
        $this->postForm('app/admin/branding', [
            'brand_name'     => 'Acme IT Help',
            'brand_subtitle' => 'Internal support',
            'brand_headline' => 'We fix things <fast>',
            'brand_tagline'  => 'Report it, track it.',
            'brand_color'    => '#1a237e',
        ], $this->admin())->assertRedirectTo('/app/admin/branding');

        $this->assertSame('Acme IT Help', $this->setting('brand_name'));
        $this->assertSame('#1A237E', $this->setting('brand_color'));
        $this->assertSame(1, $this->db->table('audit_log')->where('action', 'admin.branding_saved')->countAllResults());

        Settings::flush();
        $page = $this->withSession([])->get('login');
        $page->assertOK();
        $html = $page->response()->getBody();
        $this->assertStringContainsString('<title>Sign in · Acme IT Help</title>', $html);
        $this->assertStringContainsString('Internal support', $html);
        $this->assertStringContainsString('We fix things &lt;fast&gt;', $html);
        $this->assertStringContainsString('--th-brand:26 35 126', $html);
        $this->assertStringContainsString('Powered by TicketHub v', $html);
        $this->assertStringContainsString('>AI</span>', $html, 'the default mark shows the new initials');
    }

    public function testAnUnreadableColourIsRefusedAndNothingIsSaved(): void
    {
        $this->postForm('app/admin/branding', ['brand_name' => 'Should not stick', 'brand_color' => '#FFD400'], $this->admin())
            ->assertRedirectTo('/app/admin/branding');

        $this->assertSame('', $this->setting('brand_color'));
        $this->assertSame('', $this->setting('brand_name'));
        $this->assertSame('warn', $_SESSION['toast']['kind'] ?? null);
        $this->assertStringContainsString('too light', $_SESSION['toast']['msg'] ?? '');
    }

    public function testOnlyAdministratorsCanChangeBranding(): void
    {
        $agent = $this->userByEmail('priya.raman@tickethub.co');
        $this->postForm('app/admin/branding', ['brand_name' => 'Hijacked'], $this->sessionFor((int) $agent['id']))->assertRedirect();

        $this->assertSame('', $this->setting('brand_name'));
    }

    public function testUploadingAValidLogoServesItWithSafeHeaders(): void
    {
        $this->attach('logo', 'logo.png', 'image/png', $this->png());
        $this->postForm('app/admin/branding', ['brand_name' => 'Acme'], $this->admin())->assertRedirectTo('/app/admin/branding');

        $name = $this->setting('brand_logo');
        $this->assertMatchesRegularExpression(Branding::NAME_PATTERN, $name);
        $this->assertFileExists(Branding::dir() . '/' . $name);

        service('superglobals')->setFilesArray([]);
        $res = $this->get('branding/' . $name);
        $res->assertOK();
        $this->assertSame('image/png', $res->response()->getHeaderLine('Content-Type'));
        $this->assertSame('nosniff', $res->response()->getHeaderLine('X-Content-Type-Options'));
        $this->assertStringContainsString('max-age=31536000', $res->response()->getHeaderLine('Cache-Control'));
        $this->assertNotFalse(getimagesizefromstring($res->response()->getBody()));

        // The sign-in page uses it instead of the initials mark.
        Settings::flush();
        $this->assertStringContainsString($name, $this->withSession([])->get('login')->response()->getBody());

        // Removing it deletes the file and brings the initials back.
        $this->postForm('app/admin/branding', ['brand_name' => 'Acme', 'remove_logo' => '1'], $this->admin());
        $this->assertSame('', $this->setting('brand_logo'));
        $this->assertFileDoesNotExist(Branding::dir() . '/' . $name);
        $this->get('branding/' . $name)->assertStatus(404);
    }

    public function testAnSvgLogoIsRefused(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"><script>alert(document.cookie)</script></svg>';
        $this->attach('logo', 'logo.svg', 'image/svg+xml', $svg);
        $this->postForm('app/admin/branding', ['brand_name' => 'Acme'], $this->admin())->assertRedirectTo('/app/admin/branding');

        $this->assertSame('', $this->setting('brand_logo'));
        $this->assertSame('', $this->setting('brand_name'), 'a refused image must not half-save the form');
        $this->assertStringContainsString('SVG', $_SESSION['toast']['msg'] ?? '');
        $this->assertSame($this->before, glob(Branding::dir() . '/*') ?: []);
    }

    public function testADisguisedScriptIsRefused(): void
    {
        $this->attach('favicon', 'favicon.png', 'image/png', "<?php echo shell_exec(\$_GET['c']); ?>\n");
        $this->postForm('app/admin/branding', [], $this->admin())->assertRedirectTo('/app/admin/branding');

        $this->assertSame('', $this->setting('brand_favicon'));
        $this->assertSame('warn', $_SESSION['toast']['kind'] ?? null);
        $this->assertSame($this->before, glob(Branding::dir() . '/*') ?: []);
    }

    public function testTheImageRouteServesOnlyTheCurrentFiles(): void
    {
        // A file in the folder that is not the configured logo is not served.
        if (! is_dir(Branding::dir())) {
            mkdir(Branding::dir(), 0775, true);
        }
        $stray = 'logo-' . str_repeat('c', 32) . '.png';
        file_put_contents(Branding::dir() . '/' . $stray, $this->png());

        $this->get('branding/' . $stray)->assertStatus(404);
        $this->get('branding/logo-nothere.png')->assertStatus(404);
    }

    public function testRestoreDefaultsClearsEverything(): void
    {
        $this->attach('logo', 'logo.png', 'image/png', $this->png());
        $this->postForm('app/admin/branding', ['brand_name' => 'Acme', 'brand_color' => '#1A237E'], $this->admin());
        $logo = $this->setting('brand_logo');
        service('superglobals')->setFilesArray([]);

        $this->postForm('app/admin/branding/reset', [], $this->admin())->assertRedirectTo('/app/admin/branding');

        foreach (Branding::KEYS as $k) {
            $this->assertSame('', $this->setting($k), $k);
        }
        $this->assertFileDoesNotExist(Branding::dir() . '/' . $logo);
    }
}
