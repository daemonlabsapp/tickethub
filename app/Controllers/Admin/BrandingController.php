<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Libraries\Audit;
use App\Libraries\Branding;
use App\Libraries\Settings;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * Admin → Branding: service name and wording, logo, favicon and brand colour.
 * Admin-only through the route group filter. Everything is validated before
 * anything is saved, so a refused colour or image leaves the old branding intact.
 */
class BrandingController extends AdminBaseController
{
    private const BACK = '/app/admin/branding';

    /**
     * Tab data: the stored branding values and what they resolve to.
     */
    public static function tabData(IncomingRequest $request, ?array $me): array
    {
        $stored = [];

        foreach (Branding::KEYS as $k) {
            $stored[$k] = Settings::get($k);
        }
        $color = Branding::color();

        return [
            'brand'        => $stored,
            'brandColor'   => $color,
            'brandPalette' => Branding::palette($color ?? Branding::DEFAULT_COLOR),
            'brandLogo'    => Branding::logoUrl(),
            'brandFavicon' => Branding::faviconName() ? Branding::faviconUrl() : null,
        ];
    }

    public function save(): RedirectResponse
    {
        $p = $this->request->getPost();

        $name     = Branding::cleanText((string) ($p['brand_name'] ?? ''), Branding::MAX_NAME);
        $subtitle = Branding::cleanText((string) ($p['brand_subtitle'] ?? ''), Branding::MAX_SUBTITLE);
        $headline = Branding::cleanText((string) ($p['brand_headline'] ?? ''), Branding::MAX_HEADLINE);
        $tagline  = Branding::cleanText((string) ($p['brand_tagline'] ?? ''), Branding::MAX_TAGLINE);
        $hide     = ! empty($p['brand_subtitle_hide']) ? '1' : '0';

        $color = trim((string) ($p['brand_color'] ?? ''));
        if ($color !== '') {
            if ($why = Branding::check($color)) {
                $this->toast($why, 'warn');

                return redirect()->to(self::BACK);
            }
            $color = (string) Branding::normalizeHex($color);
            if ($color === Branding::DEFAULT_COLOR) {
                $color = '';
            }
        }

        // Images: validate both before storing either.
        $prepared = [];

        foreach (['logo' => 'Logo', 'favicon' => 'Favicon'] as $field => $label) {
            $file = $this->request->getFile($field);
            if (! $file instanceof UploadedFile || $file->getError() === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if (! $this->isRealUpload($file)) {
                $shown = $field === 'logo' ? lang('Admin.msg.branding.logo') : lang('Admin.msg.branding.favicon');
                $this->toast($file->getError() === UPLOAD_ERR_INI_SIZE || $file->getError() === UPLOAD_ERR_FORM_SIZE
                    ? lang('Admin.msg.branding.uploadTooLarge', [$shown])
                    : lang('Admin.msg.branding.uploadFailed', [$shown]), 'warn');

                return redirect()->to(self::BACK);
            }
            $img = Branding::prepareImage($file->getTempName(), $label);
            if (! $img['ok']) {
                $this->toast($img['error'], 'warn');

                return redirect()->to(self::BACK);
            }
            $prepared[$field] = $img;
        }

        Settings::saveMany([
            'brand_name'          => $name === Branding::DEFAULT_NAME ? '' : $name,
            'brand_subtitle'      => $subtitle,
            'brand_subtitle_hide' => $hide,
            'brand_headline'      => $headline,
            'brand_tagline'       => $tagline,
            'brand_color'         => $color,
        ]);

        $changes = [];

        foreach (['logo' => 'brand_logo', 'favicon' => 'brand_favicon'] as $field => $key) {
            $old = Settings::get($key);
            if (isset($prepared[$field])) {
                $new = Branding::storeImage($prepared[$field], $field);
                Settings::set($key, $new);
                Branding::deleteImage($old ?: null);
                $changes[] = $field . ' uploaded';
            } elseif (! empty($p['remove_' . $field]) && $old !== '') {
                Settings::set($key, '');
                Branding::deleteImage($old);
                $changes[] = $field . ' removed';
            }
        }

        Audit::log('admin.branding_saved', trim(($name ?: Branding::DEFAULT_NAME) . ($color ? ' · ' . $color : '') . ($changes ? ' · ' . implode(', ', $changes) : '')));
        $this->toast(lang('Admin.msg.branding.saved'));

        return redirect()->to(self::BACK);
    }

    /**
     * Everything back to the stock TicketHub look; stored images are deleted.
     */
    public function reset(): RedirectResponse
    {
        foreach (['brand_logo', 'brand_favicon'] as $key) {
            Branding::deleteImage(Settings::get($key) ?: null);
        }
        Settings::saveMany(array_fill_keys(Branding::KEYS, ''));
        Audit::log('admin.branding_reset', 'Branding restored to the defaults');
        $this->toast(lang('Admin.msg.branding.reset'));

        return redirect()->to(self::BACK);
    }

    /**
     * A file PHP received through this request's upload. The test suite builds
     * $_FILES by hand, where is_uploaded_file() cannot be true.
     */
    private function isRealUpload(UploadedFile $file): bool
    {
        if ($file->getError() !== UPLOAD_ERR_OK || $file->getTempName() === '') {
            return false;
        }

        return ENVIRONMENT === 'testing' ? is_file($file->getTempName()) : is_uploaded_file($file->getTempName());
    }
}
