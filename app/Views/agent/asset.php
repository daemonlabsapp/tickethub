<?= $this->extend('layouts/agent') ?>
<?= $this->section('content') ?>

<?php
  helper('asset_i18n');
  $holder    = $a['user_id'] ? ($users[(int) $a['user_id']] ?? null) : null;
  $statusCls = TH_ASSET_STATUS[$a['status']] ?? TH_ASSET_STATUS['In stock'];
  $assignUrl = site_url('app/assets/' . $a['id'] . '/assign-search');
?>
<div class="p-5 max-w-[1100px] mx-auto fade-in">
  <a href="<?= site_url('app/assets') ?>" class="inline-flex items-center gap-1 text-[12px] text-muted hover:text-ink mb-3"><?= th_icon('back', 'w-3.5 h-3.5') ?> <?= lang('Assets.show.back') ?></a>

  <div class="bg-white border border-line rounded-xl shadow-card p-5 mb-4">
    <div class="flex flex-wrap items-center gap-2">
      <span class="font-mono text-[12px] text-faint"><?= esc($a['tag']) ?></span>
      <span class="inline-flex items-center h-[20px] px-2 rounded-sm border text-[11px] font-semibold <?= $statusCls ?>"><?= esc(th_t('Common.assetStatus.' . $a['status'], $a['status'])) ?></span>
      <span class="text-[12px] text-muted"><?= esc(th_t('Assets.type.' . $a['type'], $a['type'])) ?></span>
      <?php if (! empty($a['pdq_device_id'])): ?>
        <span class="inline-flex items-center h-[18px] px-1.5 rounded-sm bg-violet-50 text-violet text-[11px] font-bold uppercase tracking-wide" title="<?= esc(lang('Assets.list.pdqBadge'), 'attr') ?>">PDQ</span>
      <?php endif ?>
      <span class="ml-auto flex items-center gap-2">
        <?= th_btn(esc(lang('Common.btn.edit')), 'type="button" data-fetch-modal="' . site_url('app/assets/' . $a['id'] . '/edit') . '"', 'ghost', 'edit') ?>
        <form method="post" action="<?= site_url('app/assets/' . $a['id'] . '/ticket') ?>">
          <?= csrf_field() ?><?= th_btn(esc(lang('Assets.show.raiseTicket')), 'type="submit"', 'brand', 'plus') ?>
        </form>
        <?php if (! empty($canManage)): ?>
        <form method="post" action="<?= site_url('app/assets/' . $a['id'] . '/delete') ?>"
              data-confirm="<?= esc(lang('Assets.show.deleteConfirm', [$a['tag']]), 'attr') ?>"
              data-confirm-label="<?= esc(lang('Common.btn.delete'), 'attr') ?>" data-confirm-title="<?= esc(lang('Assets.show.deleteTitle'), 'attr') ?>">
          <?= csrf_field() ?><?= th_btn(esc(lang('Common.btn.delete')), 'type="submit"', 'danger', 'trash') ?>
        </form>
        <?php endif ?>
      </span>
    </div>

    <div class="flex items-center gap-3 mt-3">
      <span class="w-11 h-11 rounded-xl bg-canvas border border-line grid place-items-center text-muted shrink-0">
        <?= th_icon(TH_ASSET_ICON[$a['type']] ?? 'server', 'w-5 h-5') ?></span>
      <div class="min-w-0">
        <h1 class="font-display text-[24px] font-semibold leading-snug truncate"><?= esc($a['name']) ?></h1>
        <p class="font-mono text-[12px] text-faint mt-0.5"><?= esc($a['model']) ?> · <?= esc($a['serial']) ?></p>
      </div>
    </div>
  </div>

  <div class="grid lg:grid-cols-3 gap-4 mb-4">
    <?= th_card(th_card_head(esc(lang('Assets.show.identity'))) . '<div class="p-4">' . th_asset_dl(th_asset_cells(th_asset_identity($a), $a)) . '</div>') ?>

    <?php
      $reassign = th_btn(esc(lang($holder ? 'Assets.show.reassign' : 'Assets.show.assign')), 'type="button" data-fetch-modal="' . $assignUrl . '"', 'ghost', 'user');
      echo th_card(th_card_head(esc(lang('Assets.show.assignment')), $reassign) . '<div class="p-4">' . th_asset_dl(th_asset_cells(th_asset_assignment($a, $holder), $a, $holder)) . '</div>');

      echo th_card(th_card_head(esc(lang('Assets.show.warranty'))) . '<div class="p-4">' . th_asset_dl(th_asset_cells(th_asset_warranty($a), $a), 'grid-cols-2 lg:grid-cols-1') . '</div>');
    ?>
  </div>

  <?php if (! empty($a['pdq_device_id'])): ?>
    <div class="mb-4"><?= th_card(th_card_head(esc(lang('Assets.show.pdq'))) . '<div class="p-4">' . th_asset_dl(th_asset_cells(th_asset_pdq($a), $a), 'grid-cols-2 sm:grid-cols-4') . '</div>') ?></div>
  <?php endif ?>

  <?php
    $rows = '';
    foreach ($related as $t) {
        $rows .= '<a href="' . site_url('app/tickets/' . $t['code']) . '" class="flex items-center gap-3 px-4 py-2.5 border-b border-line last:border-0 row-hover">'
            . '<i class="led ' . (TH_PRIORITY[$t['priority']]['dot'] ?? 'bg-dot-low') . '"></i>'
            . '<span class="font-mono text-[11px] text-faint w-[70px]">' . esc($t['code']) . '</span>'
            . '<span class="text-[13px] text-ink truncate flex-1">' . esc($t['subject']) . '</span>'
            . th_status_chip($t['status']) . '</a>';
    }
    if (! $rows) {
        $rows = th_empty('inbox', lang('Assets.show.noTicketsTitle'), lang('Assets.show.noTicketsBody'));
    }
    echo th_card(th_card_head(esc(lang('Assets.show.linked', [count($related)]))) . '<div>' . $rows . '</div>');
  ?>
</div>
<?= $this->endSection() ?>
