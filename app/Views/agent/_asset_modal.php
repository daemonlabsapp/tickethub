<?php
/**
 * Quick-look asset preview. Deliberately a modal: it opens from the ticket
 * sidebar, where navigating away would cost the agent a half-typed reply.
 * The full record lives at /app/assets/{id} — see the footer link.
 * Field sets come from th_asset_*() so this and agent/asset.php cannot drift.
 */
helper('asset_i18n');
$holder    = $a['user_id'] ? ($users[(int) $a['user_id']] ?? null) : null;
$statusCls = TH_ASSET_STATUS[$a['status']] ?? TH_ASSET_STATUS['In stock'];

$section = static function (string $title, string $inner, string $right = ''): string {
    return '<div class="mt-4 first:mt-0">'
        . '<div class="flex items-center justify-between mb-2">'
        . '<h3 class="text-[11px] font-semibold uppercase tracking-[.09em] text-faint">' . esc($title) . '</h3>'
        . $right . '</div>' . $inner . '</div>';
};

// Delete is supervisory; everyone else gets the spacer so the buttons keep their layout.
$footer = (! empty($canManage)
    ? '<form method="post" action="' . site_url('app/assets/' . $a['id'] . '/delete') . '"'
        . ' data-confirm="' . esc(lang('Assets.show.deleteConfirm', [$a['tag']]), 'attr') . '"'
        . ' data-confirm-label="' . esc(lang('Common.btn.delete'), 'attr') . '" data-confirm-title="' . esc(lang('Assets.show.deleteTitle'), 'attr') . '" class="mr-auto">'
        . '<input type="hidden" name="' . csrf_token() . '" value="' . csrf_hash() . '">'
        . th_btn(esc(lang('Common.btn.delete')), 'type="submit"', 'danger', '', 'md') . '</form>'
    : '<span class="mr-auto"></span>')
    . '<a href="' . site_url('app/assets/' . $a['id']) . '" class="inline-flex items-center gap-1.5 h-9 px-3.5 rounded-lg border border-line bg-white text-[13px] font-medium text-ink-500 hover:bg-canvas">'
    . th_icon('ext', 'w-3.5 h-3.5') . esc(lang('Assets.show.openRecord')) . '</a>'
    . th_btn(esc(lang('Common.btn.edit')), 'type="button" data-fetch-modal="' . site_url('app/assets/' . $a['id'] . '/edit') . '"', 'ghost', '', 'md')
    . th_btn(esc(lang('Common.btn.close')), 'type="button" data-close-modal', 'ghost', '', 'md')
    . '<form method="post" action="' . site_url('app/assets/' . $a['id'] . '/ticket') . '">'
    . '<input type="hidden" name="' . csrf_token() . '" value="' . csrf_hash() . '">'
    . th_btn(esc(lang('Assets.show.raiseTicket')), 'type="submit"', 'brand', '', 'md') . '</form>';
?>
<div data-modal-title="<?= esc($a['name'], 'attr') ?>"
     data-modal-sub="<?= esc($a['tag'] . ' · ' . $a['model'], 'attr') ?>"
     data-modal-width="max-w-lg"
     data-modal-footer="<?= esc($footer, 'attr') ?>">

  <div class="flex flex-wrap items-center gap-2 pb-3 border-b border-line">
    <span class="w-9 h-9 rounded-lg bg-canvas border border-line grid place-items-center text-muted shrink-0">
      <?= th_icon(TH_ASSET_ICON[$a['type']] ?? 'server', 'w-[18px] h-[18px]') ?></span>
    <span class="inline-flex items-center h-[22px] px-2 rounded-md border text-[11px] font-semibold <?= $statusCls ?>"><?= esc(th_t('Common.assetStatus.' . $a['status'], $a['status'])) ?></span>
    <span class="text-[13px] text-muted"><?= esc(th_t('Assets.type.' . $a['type'], $a['type'])) ?></span>
    <?php if (! empty($a['pdq_device_id'])): ?>
      <span class="inline-flex items-center h-[18px] px-1.5 rounded-sm bg-violet-50 text-violet text-[11px] font-bold uppercase tracking-wide" title="<?= esc(lang('Assets.list.pdqBadge'), 'attr') ?>">PDQ</span>
    <?php endif ?>
  </div>

  <?php
    $reassign = '<button type="button" data-fetch-modal="' . site_url('app/assets/' . $a['id'] . '/assign-search') . '"'
        . ' class="text-[12px] text-brand font-medium hover:underline">' . esc(lang($holder ? 'Assets.show.reassign' : 'Assets.show.assignSomeone')) . '</button>';

    echo $section(lang('Assets.show.identity'), th_asset_dl(th_asset_cells(th_asset_identity($a), $a)));
    echo $section(lang('Assets.show.assignment'), th_asset_dl(th_asset_cells(th_asset_assignment($a, $holder), $a, $holder)), $reassign);
    echo $section(lang('Assets.show.warranty'), th_asset_dl(th_asset_cells(th_asset_warranty($a), $a)));

    if (! empty($a['pdq_device_id'])) {
        echo $section(lang('Assets.show.pdq'), th_asset_dl(th_asset_cells(th_asset_pdq($a), $a)));
    }
  ?>

  <div class="mt-4 pt-4 border-t border-line">
    <h3 class="text-[11px] font-semibold uppercase tracking-[.09em] text-faint mb-2">
      <?= $related ? esc(lang('Assets.show.linked', [count($related)])) : lang('Assets.show.linkedHeading') ?>
    </h3>
    <?php if ($related): ?>
      <?php foreach ($related as $t): ?>
      <a href="<?= site_url('app/tickets/' . $t['code']) ?>" class="w-full flex items-center gap-2 py-1.5 text-left hover:text-brand">
        <i class="led <?= TH_PRIORITY[$t['priority']]['dot'] ?? 'bg-dot-low' ?>"></i>
        <span class="font-mono text-[12px] text-faint shrink-0"><?= esc($t['code']) ?></span>
        <span class="text-[13px] truncate flex-1"><?= esc($t['subject']) ?></span>
        <?= th_status_chip($t['status']) ?>
      </a>
      <?php endforeach ?>
    <?php else: ?>
      <p class="text-[13px] text-muted"><?= lang('Assets.show.noTickets') ?></p>
    <?php endif ?>
  </div>
</div>
