<?php

declare(strict_types=1);

/**
 * Translates the field lists th_asset_identity/assignment/warranty/pdq()
 * (tickethub_helper.php) return, so agent/asset.php and the asset quick-look
 * modal can share them in any locale. Labels are looked up by their English
 * text under Assets.dl; the few values that are words (type, status, holder,
 * time remaining) are rebuilt from the asset itself.
 *
 * Load with helper('asset_i18n'); it loads helper('i18n') too.
 */
helper('i18n');

if (! function_exists('th_asset_cells')) {
    /**
     * @param list<array{0:string,1:string,2?:string}> $cells from a th_asset_*() helper
     *
     * @return list<array{0:string,1:string,2?:string}>
     */
    function th_asset_cells(array $cells, array $a, ?array $holder = null): array
    {
        foreach ($cells as &$c) {
            switch ($c[0]) {
                case 'Type':
                    $c[1] = esc(th_t('Assets.type.' . $a['type'], (string) $a['type']));
                    break;

                case 'Status':
                    $c[1] = esc(th_t('Common.assetStatus.' . $a['status'], (string) $a['status']));
                    break;

                case 'Assigned to':
                    if (! $holder) {
                        $c[1] = '<span class="text-faint italic">' . esc(lang('Assets.unassigned')) . '</span>';
                    }
                    break;

                case 'Remaining':
                    $wts = ! empty($a['warranty_until']) ? strtotime($a['warranty_until']) : null;
                    if ($wts !== null && $wts !== false) {
                        $c[1] = $wts < time()
                            ? esc(lang('Assets.expiredAgo', [th_dur(time() - $wts)]))
                            : esc(lang('Assets.left', [th_dur($wts - time())]));
                    }
                    break;
            }
            $c[0] = th_t('Assets.dl.' . $c[0], $c[0]);
        }
        unset($c);

        return $cells;
    }
}
