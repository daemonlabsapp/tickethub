<?php

use App\Libraries\Branding;
use App\Libraries\Settings;

/** Admin → Branding tab. */
return [
    'label' => lang('Admin.branding.label'),
    'icon'  => 'star',
    'order' => 100,
    'data'  => static function ($request, $me): array {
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
    },
];
