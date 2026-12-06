<?= $this->extend('layouts/agent') ?>
<?= $this->section('content') ?>
<?php helper('i18n'); ?>

<div class="p-5 max-w-[1400px] mx-auto fade-in">
  <div class="flex flex-wrap items-end justify-between gap-3 mb-5">
    <div>
      <h1 class="font-display text-[24px] font-semibold text-ink"><?= lang('Catalog.title') ?></h1>
      <p class="text-[13px] text-muted mt-1"><?= lang('Catalog.intro') ?></p>
    </div>
    <?php if (! empty($canManage)): ?><?= th_btn(esc(lang('Catalog.addItem')), 'data-modal="addCatalog"', 'brand', 'plus') ?><?php endif ?>
  </div>
  <?= view('partials/catalog_grid', [
      'items' => $items, 'cat' => $cat,
      'baseUrl' => site_url('app/catalog'),
      'requestUrlFn' => static fn (int $id) => site_url('app/catalog/' . $id . '/request'),
      'onBehalf' => true, 'requesters' => $requesters, 'editable' => ! empty($canManage),
  ]) ?>
</div>
<?= $this->endSection() ?>
