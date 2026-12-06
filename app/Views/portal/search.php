<?= $this->extend('layouts/portal') ?>
<?= $this->section('content') ?>

<?php // The portal search form submitted without JavaScript: the same form, with the results under it. ?>
<div class="max-w-[1120px] mx-auto px-5 py-8 fade-in">
  <h1 class="font-display text-[24px] font-semibold mb-5"><?= lang('Portal.search.title') ?></h1>
  <form role="search" method="get" action="<?= site_url('portal/search') ?>" class="relative max-w-[560px] mb-4">
    <span class="absolute left-3 top-1/2 -translate-y-1/2 text-faint pointer-events-none" aria-hidden="true"><?= th_icon('search', 'w-4 h-4') ?></span>
    <input id="portalSearch" name="q" type="search" value="<?= esc($q, 'attr') ?>" data-search-url="<?= site_url('portal/search') ?>" autocomplete="off" aria-controls="portalResults"
      placeholder="<?= esc(lang('Portal.home.searchPlaceholder'), 'attr') ?>" aria-label="<?= esc(lang('Portal.home.searchPlaceholder'), 'attr') ?>"
      class="w-full h-10 pl-9 pr-3 rounded-lg border border-line bg-white text-[14px] text-ink placeholder:text-faint focus:border-brand">
    <div id="portalResults" class="absolute left-0 right-0 top-12 bg-white rounded-xl shadow-pop border border-line overflow-hidden hidden z-20"></div>
    <p data-portal-status class="sr-only" aria-live="polite"></p>
  </form>
  <div class="max-w-[560px] bg-white rounded-xl border border-line overflow-hidden">
    <?= view('portal/_search_results', ['arts' => $arts, 'items' => $items, 'q' => $q, 'tickets' => $tickets]) ?>
  </div>
</div>

<?= $this->endSection() ?>
