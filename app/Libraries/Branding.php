<?php

declare(strict_types=1);

namespace App\Libraries;

use RuntimeException;
use Throwable;

/**
 * Admin → Branding: the service name, subtitle, sign-in headline and tagline,
 * logo, favicon and brand colour.
 *
 * Everything is stored in the settings table (keys in KEYS). Accessors never
 * throw: a page that cannot reach the database falls back to the defaults.
 *
 * Colour: the design system resolves every brand utility through the
 * --th-brand* RGB triplets (resources/css/app.css). css() re-declares those for
 * the light and dark themes from one hex colour — hover and tint shades, a
 * dark-theme variant light enough to read on the dark surfaces, and the text
 * colour for brand-filled controls chosen by WCAG contrast. check() refuses a
 * colour too light to read as text or a fill on the page background.
 *
 * Images: PNG, JPEG or WebP only (never SVG — it can carry script), at most
 * 512 KB, checked by content (getimagesize + finfo, not the file name) and
 * re-encoded through GD when available, which drops anything appended to or
 * hidden in the file. Stored under writable/uploads/branding with a random name
 * and served by BrandAssetController.
 */
final class Branding
{
    public const DEFAULT_NAME  = 'TicketHub';
    public const DEFAULT_COLOR = '#0E7C6B';
    public const KEYS          = [
        'brand_name', 'brand_subtitle', 'brand_subtitle_hide', 'brand_headline', 'brand_tagline',
        'brand_color', 'brand_logo', 'brand_favicon',
    ];

    /**
     * Field limits (characters).
     */
    public const MAX_NAME = 60;

    public const MAX_SUBTITLE  = 40;
    public const MAX_HEADLINE  = 120;
    public const MAX_TAGLINE   = 300;
    public const MAX_BYTES     = 512 * 1024;
    public const MAX_DIMENSION = 2048;
    public const MIN_DIMENSION = 16;

    /**
     * Brand as text/fill against the light page background (WCAG 1.4.11 / large text).
     */
    public const MIN_PAGE_CONTRAST = 3.0;

    /**
     * Text on a brand fill, and the dark-theme brand against the dark surface.
     */
    public const MIN_TEXT_CONTRAST = 4.5;

    /**
     * Stored file names: what we generate, nothing else is ever served or deleted.
     */
    public const NAME_PATTERN = '/^(logo|favicon)-[a-f0-9]{32}\.(png|jpg|webp)$/';

    private const WHITE        = [255, 255, 255];
    private const BLACK        = [0, 0, 0];
    private const INK          = [16, 20, 28];
    private const LIGHT_CANVAS = [241, 243, 247];
    private const DARK_SURFACE = [23, 28, 38];
    private const DARK_CANVAS  = [15, 19, 26];

    /**
     * IMAGETYPE_* => [extension, MIME type].
     */
    private const IMAGE_TYPES = [
        IMAGETYPE_PNG  => ['png', 'image/png'],
        IMAGETYPE_JPEG => ['jpg', 'image/jpeg'],
        IMAGETYPE_WEBP => ['webp', 'image/webp'],
    ];

    private const EXT_MIME = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'];

    // ================================================================ settings

    private static function setting(string $key): string
    {
        try {
            return trim(Settings::get($key));
        } catch (Throwable) {
            return '';
        }
    }

    public static function name(): string
    {
        return self::setting('brand_name') ?: self::DEFAULT_NAME;
    }

    public static function isDefaultName(): bool
    {
        return self::name() === self::DEFAULT_NAME;
    }

    /**
     * Subtitle under the wordmark; '' when the admin hid it.
     */
    public static function subtitle(): string
    {
        if (self::setting('brand_subtitle_hide') === '1') {
            return '';
        }

        return self::setting('brand_subtitle') ?: lang('Common.tagline');
    }

    public static function headline(): string
    {
        return self::setting('brand_headline') ?: lang('Auth.login.pitch');
    }

    public static function tagline(): string
    {
        return self::setting('brand_tagline') ?: lang('Auth.login.pitchBody');
    }

    /**
     * The custom brand colour as #RRGGBB, or null for the built-in palette.
     */
    public static function color(): ?string
    {
        $hex = self::normalizeHex(self::setting('brand_color'));

        return $hex === self::DEFAULT_COLOR ? null : $hex;
    }

    /**
     * "TicketHub v1.2" — or "Powered by TicketHub v1.2" once the service is renamed.
     */
    public static function versionLabel(): string
    {
        $version = defined('TICKETHUB_VERSION') ? TICKETHUB_VERSION : '';

        return self::isDefaultName()
            ? lang('Common.version', [$version])
            : lang('Auth.brand.poweredBy', [$version]);
    }

    public static function logoName(): ?string
    {
        $n = self::setting('brand_logo');

        return preg_match(self::NAME_PATTERN, $n) ? $n : null;
    }

    public static function faviconName(): ?string
    {
        $n = self::setting('brand_favicon');

        return preg_match(self::NAME_PATTERN, $n) ? $n : null;
    }

    public static function logoUrl(): ?string
    {
        $n = self::logoName();

        return $n ? site_url('branding/' . $n) : null;
    }

    /**
     * The favicon, or the logo when no separate favicon was uploaded; null = the stock favicon.ico.
     */
    public static function faviconUrl(): ?string
    {
        $n = self::faviconName() ?? self::logoName();

        return $n ? site_url('branding/' . $n) : null;
    }

    /**
     * Up to two letters for the default mark: "TicketHub" → TH, "Acme IT" → AI.
     */
    public static function initials(?string $name = null): string
    {
        $name  = trim($name ?? self::name());
        $words = preg_split('/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return 'TH';
        }
        if (count($words) >= 2) {
            return mb_strtoupper(mb_substr($words[0], 0, 1) . mb_substr($words[1], 0, 1));
        }
        preg_match_all('/\p{Lu}/u', $words[0], $caps);
        if (count($caps[0]) >= 2) {
            return $caps[0][0] . $caps[0][1];
        }

        return mb_strtoupper(mb_substr($words[0], 0, 2));
    }

    /**
     * The mark beside the wordmark: the uploaded logo, or the initials tile.
     * $size 28 (sidebar, portal header) or 32 (sign-in pages). Decorative —
     * the service name is always written next to it.
     */
    public static function mark(int $size = 28): string
    {
        $big = $size >= 32;
        if ($url = self::logoUrl()) {
            return '<img src="' . esc($url, 'attr') . '" alt="" class="' . ($big ? 'h-8' : 'h-7')
                . ' max-w-[140px] object-contain shrink-0">';
        }

        return '<span class="' . ($big ? 'w-8 h-8 text-[14px]' : 'w-7 h-7 text-[13px]')
            . ' rounded-md bg-brand grid place-items-center font-display font-bold text-white shrink-0" aria-hidden="true">'
            . esc(self::initials()) . '</span>';
    }

    /**
     * Favicon link and the brand-colour style block for <head>; '' when nothing is customised.
     */
    public static function headTags(): string
    {
        $out = '';
        if ($fav = self::faviconUrl()) {
            $mime = self::mimeFor((string) (self::faviconName() ?? self::logoName()));
            $out .= '<link rel="icon" href="' . esc($fav, 'attr') . '" type="' . $mime . '">' . "\n";
        }
        if (($hex = self::color()) !== null && ($css = self::css($hex)) !== '') {
            // style-src allows inline styles today; the nonce keeps this working if
            // the policy is ever tightened to nonces only. The CSS holds integers only.
            $out .= '<style' . Csp::attr() . '>' . $css . "</style>\n";
        }

        return $out;
    }

    /**
     * One-line text for a setting: no control characters, collapsed spaces, capped.
     */
    public static function cleanText(string $value, int $max): string
    {
        $value = preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $value) ?? '';
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return mb_substr($value, 0, $max);
    }

    // ============================================================ colour maths

    /**
     * '#0e7c6b', '0E7C6B' or '#abc' → '#0E7C6B' / '#AABBCC'; anything else → null.
     */
    public static function normalizeHex(string $value): ?string
    {
        $v = ltrim(trim($value), '#');
        if (preg_match('/^[0-9a-fA-F]{3}$/', $v)) {
            $v = $v[0] . $v[0] . $v[1] . $v[1] . $v[2] . $v[2];
        }
        if (! preg_match('/^[0-9a-fA-F]{6}$/', $v)) {
            return null;
        }

        return '#' . strtoupper($v);
    }

    /**
     * @return array{0:int,1:int,2:int}
     */
    public static function hexToRgb(string $hex): array
    {
        $h = ltrim((string) self::normalizeHex($hex), '#') ?: '000000';

        return [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))];
    }

    public static function rgbToHex(array $rgb): string
    {
        return sprintf('#%02X%02X%02X', $rgb[0], $rgb[1], $rgb[2]);
    }

    /**
     * WCAG 2 relative luminance, 0 (black) … 1 (white).
     */
    public static function luminance(array $rgb): float
    {
        $lin = static function (int $c): float {
            $s = $c / 255;

            return $s <= 0.04045 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $lin((int) $rgb[0]) + 0.7152 * $lin((int) $rgb[1]) + 0.0722 * $lin((int) $rgb[2]);
    }

    /**
     * WCAG contrast ratio, 1 … 21.
     */
    public static function contrast(array $a, array $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /**
     * $a moved towards $b by $t (0 … 1).
     */
    public static function mix(array $a, array $b, float $t): array
    {
        $t = max(0.0, min(1.0, $t));

        return [
            (int) round($a[0] + ($b[0] - $a[0]) * $t),
            (int) round($a[1] + ($b[1] - $a[1]) * $t),
            (int) round($a[2] + ($b[2] - $a[2]) * $t),
        ];
    }

    /**
     * Why this colour cannot be the brand colour, or null when it can.
     * Brand is used both as a fill (buttons, the mark) and as text (links,
     * counts, focus rings) on the light page, so it needs 3:1 against the page
     * background. Text on a brand fill is then picked white or dark for 4.5:1.
     */
    public static function check(string $value): ?string
    {
        $hex = self::normalizeHex($value);
        if ($hex === null) {
            return 'Brand colour must be a hex colour such as #0E7C6B.';
        }
        $rgb  = self::hexToRgb($hex);
        $page = self::contrast($rgb, self::LIGHT_CANVAS);
        if ($page < self::MIN_PAGE_CONTRAST) {
            return sprintf(
                '%s is too light to read on the page background or behind white text (%.1f:1 against the page; it needs at least %.0f:1). Pick a darker shade.',
                $hex,
                floor($page * 10) / 10,
                self::MIN_PAGE_CONTRAST,
            );
        }

        return null;
    }

    /**
     * Every shade the stylesheet needs for one brand colour.
     *
     * @return array{light: array<string, array{0:int,1:int,2:int}>, dark: array<string, array{0:int,1:int,2:int}>, sidebar100: array{0:int,1:int,2:int}, onBrandText: string, ratios: array<string, float>}
     */
    public static function palette(string $hex): array
    {
        $rgb = self::hexToRgb($hex);

        // Text on brand fills (light theme): white when it reads, else dark.
        if (self::contrast($rgb, self::WHITE) >= self::MIN_TEXT_CONTRAST) {
            $on = self::WHITE;
        } elseif (self::contrast($rgb, self::INK) >= self::MIN_TEXT_CONTRAST) {
            $on = self::INK;
        } else {
            $on = self::contrast($rgb, self::BLACK) > self::contrast($rgb, self::WHITE) ? self::BLACK : self::WHITE;
        }
        $whiteText = $on === self::WHITE;

        // Hover moves away from the text colour, so hovering never costs contrast.
        if ($whiteText) {
            $hover = self::luminance($rgb) < 0.02 ? self::mix($rgb, self::WHITE, 0.15) : self::mix($rgb, self::BLACK, 0.15);
        } else {
            $hover = self::mix($rgb, self::WHITE, 0.15);
        }

        // Dark theme: lighten until it reads on the dark surface (text on dark
        // brand fills is the dark surface colour there, so that contrast is the same).
        $dark = $rgb;

        for ($t = 0.05; self::contrast($dark, self::DARK_SURFACE) < self::MIN_TEXT_CONTRAST && $t <= 1.0; $t += 0.05) {
            $dark = self::mix($rgb, self::WHITE, $t);
        }

        $light100 = self::mix($rgb, self::WHITE, 0.8);

        return [
            'light' => [
                'brand'    => $rgb,
                'brand600' => $hover,
                'brand100' => $light100,
                'brand50'  => self::mix($rgb, self::WHITE, 0.9),
                'onBrand'  => $on,
            ],
            'dark' => [
                'brand'    => $dark,
                'brand600' => self::mix($dark, self::WHITE, 0.12),
                'brand100' => self::mix($dark, self::DARK_CANVAS, 0.63),
                'brand50'  => self::mix($dark, self::DARK_CANVAS, 0.85),
                'onBrand'  => self::DARK_SURFACE,
            ],
            'sidebar100'  => $light100,
            'onBrandText' => $whiteText ? 'white' : 'dark',
            'ratios'      => [
                'page'     => round(self::contrast($rgb, self::LIGHT_CANVAS), 2),
                'onBrand'  => round(self::contrast($rgb, $on), 2),
                'darkPage' => round(self::contrast($dark, self::DARK_SURFACE), 2),
            ],
        ];
    }

    /**
     * The CSS overriding the brand variables for $hex; '' for an invalid colour.
     */
    public static function css(?string $hex): string
    {
        if ($hex === null || self::normalizeHex($hex) === null) {
            return '';
        }
        $p   = self::palette($hex);
        $t   = static fn (array $c): string => $c[0] . ' ' . $c[1] . ' ' . $c[2];
        $set = static fn (array $v): string => '--th-brand:' . $t($v['brand']) . ';--th-brand-600:' . $t($v['brand600'])
            . ';--th-brand-100:' . $t($v['brand100']) . ';--th-brand-50:' . $t($v['brand50']) . ';--th-on-brand:' . $t($v['onBrand']);
        $dark = $set($p['dark']);

        return ':root{' . $set($p['light']) . '}'
            . ':root[data-theme="dark"]{' . $dark . '}'
            . '@media (prefers-color-scheme: dark){:root:not([data-theme="light"]){' . $dark . '}}'
            // The sidebar and sign-in panel are dark in both themes: their accent is the light tint.
            . '.th-inverse,.sidebar{--th-brand-100:' . $t($p['sidebar100']) . '}'
            // Brand-filled controls are written "bg-brand text-white"; a light brand needs dark text.
            . '.bg-brand.text-white{color:rgb(var(--th-on-brand))}';
    }

    // ================================================================== images

    public static function dir(): string
    {
        return WRITEPATH . 'uploads/branding';
    }

    public static function mimeFor(string $name): string
    {
        return self::EXT_MIME[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    /**
     * Validate an uploaded image by its content and return clean bytes to store.
     *
     * @return array{ok: false, error: string}|array{ok: true, bytes: string, ext: string, mime: string, width: int, height: int}
     */
    public static function prepareImage(string $path, string $label = 'Logo'): array
    {
        $fail = static fn (string $why): array => ['ok' => false, 'error' => $label . ': ' . $why];

        if ($path === '' || ! is_file($path)) {
            return $fail('the upload did not arrive — try again.');
        }
        $size = (int) filesize($path);
        if ($size === 0) {
            return $fail('the file is empty.');
        }
        if ($size > self::MAX_BYTES) {
            return $fail('the file is larger than 512 KB.');
        }

        $info = @getimagesize($path);
        if ($info === false || ! isset(self::IMAGE_TYPES[$info[2]])) {
            return $fail('use a PNG, JPEG or WebP image. SVG and other formats are not accepted.');
        }
        [$ext, $mime] = self::IMAGE_TYPES[$info[2]];

        // A second, independent look at the bytes: libmagic must agree.
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $found = $finfo ? (string) finfo_file($finfo, $path) : '';
            if ($found !== $mime) {
                return $fail('the file content does not match a ' . strtoupper($ext) . ' image.');
            }
        }

        [$w, $h] = [(int) $info[0], (int) $info[1]];
        if ($w < self::MIN_DIMENSION || $h < self::MIN_DIMENSION) {
            return $fail('the image is too small (at least ' . self::MIN_DIMENSION . ' × ' . self::MIN_DIMENSION . ' pixels).');
        }
        if ($w > self::MAX_DIMENSION || $h > self::MAX_DIMENSION) {
            return $fail('the image is too large (at most ' . self::MAX_DIMENSION . ' × ' . self::MAX_DIMENSION . ' pixels).');
        }

        $bytes = (string) file_get_contents($path);

        // Re-encode: the stored file is pixels we wrote, not the uploaded bytes.
        $writer = ['png' => 'imagepng', 'jpg' => 'imagejpeg', 'webp' => 'imagewebp'][$ext];
        if (function_exists('imagecreatefromstring') && function_exists($writer)) {
            $im = @imagecreatefromstring($bytes);
            if ($im === false) {
                return $fail('the image could not be read. Save it again as PNG, JPEG or WebP.');
            }
            if ($ext !== 'jpg') {
                imagepalettetotruecolor($im);
                imagealphablending($im, false);
                imagesavealpha($im, true);
            }
            ob_start();
            $ok = match ($ext) {
                'png'  => imagepng($im, null, 9),
                'jpg'  => imagejpeg($im, null, 90),
                'webp' => imagewebp($im, null, 90),
            };
            $clean = (string) ob_get_clean();
            imagedestroy($im);
            if (! $ok || $clean === '') {
                return $fail('the image could not be processed.');
            }
            $bytes = $clean;
        }

        return ['ok' => true, 'bytes' => $bytes, 'ext' => $ext, 'mime' => $mime, 'width' => $w, 'height' => $h];
    }

    /**
     * Write prepared bytes under a fresh random name; returns the name.
     */
    public static function storeImage(array $prepared, string $kind): string
    {
        $kind = $kind === 'favicon' ? 'favicon' : 'logo';
        $dir  = self::dir();
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $name = $kind . '-' . bin2hex(random_bytes(16)) . '.' . $prepared['ext'];
        if (file_put_contents($dir . '/' . $name, $prepared['bytes'], LOCK_EX) === false) {
            throw new RuntimeException('Could not write ' . $dir . '/' . $name);
        }

        return $name;
    }

    /**
     * Remove a stored image. Only names this class generates are touched.
     */
    public static function deleteImage(?string $name): void
    {
        if ($name !== null && preg_match(self::NAME_PATTERN, $name) && is_file(self::dir() . '/' . $name)) {
            @unlink(self::dir() . '/' . $name);
        }
    }

    /**
     * Filesystem path of a file the public route may serve: the current logo or favicon only.
     */
    public static function servablePath(string $name): ?string
    {
        if (! preg_match(self::NAME_PATTERN, $name) || ! in_array($name, [self::logoName(), self::faviconName()], true)) {
            return null;
        }
        $path = self::dir() . '/' . $name;

        return is_file($path) ? $path : null;
    }
}
