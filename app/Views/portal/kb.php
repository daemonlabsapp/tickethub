<?= $this->extend('layouts/portal') ?>
<?= $this->section('content') ?>

<?php
helper('i18n');
// 'All' is the controller's sentinel value for "no category filter"; only its label is translated.
$cats = array_merge(['All'], array_values(array_unique(array_column($articles, 'category'))));
$list = array_values(array_filter($articles, static fn ($a) => $cat === 'All' || $a['category'] === $cat));
?>
<div class="max-w-[1120px] mx-auto px-5 py-8 fade-in">
  <h1 class="font-display text-[24px] font-semibold"><?= lang('Portal.kb.title') ?></h1>
  <p class="text-[13px] text-muted mt-1 mb-5"><?= lang('Portal.kb.intro') ?></p>
  <?php // Same live search as the portal home hero: app.js binds #portalSearch / #portalResults.
        // A real GET form, so Enter searches without JavaScript too. ?>
  <form role="search" method="get" action="<?= site_url('portal/search') ?>" class="relative max-w-[560px] mb-4">
    <span class="absolute left-3 top-1/2 -translate-y-1/2 text-faint pointer-events-none" aria-hidden="true"><?= th_icon('search', 'w-4 h-4') ?></span>
    <input id="portalSearch" name="q" type="search" data-search-url="<?= site_url('portal/search') ?>" autocomplete="off" aria-controls="portalResults"
      placeholder="<?= esc(lang('Portal.home.searchPlaceholder'), 'attr') ?>" aria-label="<?= esc(lang('Portal.home.searchPlaceholder'), 'attr') ?>"
      class="w-full h-10 pl-9 pr-3 rounded-lg border border-line bg-white text-[14px] text-ink placeholder:text-faint focus:border-brand">
    <div id="portalResults" class="absolute left-0 right-0 top-12 bg-white rounded-xl shadow-pop border border-line overflow-hidden hidden z-20"></div>
    <p data-portal-status class="sr-only" aria-live="polite"></p>
  </form>
  <div class="flex flex-wrap gap-1.5 mb-4">
    <?php foreach ($cats as $c): $on = $cat === $c; ?>
    <a href="<?= site_url('portal/kb') . ($c === 'All' ? '' : '?cat=' . urlencode($c)) ?>"<?= $on ? ' aria-current="page"' : '' ?> class="h-8 px-3 rounded-lg text-[13px] font-medium border transition inline-flex items-center
      <?= $on ? 'bg-emphasis text-on-emphasis border-emphasis' : 'bg-white text-muted border-line hover:text-ink' ?>"><?= esc($c === 'All' ? lang('Portal.kb.all') : $c) ?></a>
    <?php endforeach ?>
  </div>
  <?php if (! $list): ?>
    <?= th_card(th_empty('book',
        lang($articles ? 'Portal.kb.emptyCatTitle' : 'Portal.kb.emptyTitle'),
        lang($articles ? 'Portal.kb.emptyCatBody' : 'Portal.kb.emptyBody'),
        '<a href="' . site_url('portal/new') . '" class="inline-flex items-center h-9 px-4 rounded-lg bg-brand text-white text-[13px] font-semibold hover:bg-brand-600">' . esc(lang('Common.btn.raiseTicket')) . '</a>')) ?>
  <?php endif ?>
  <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-3">
    <?php foreach ($list as $a): ?>
    <a href="<?= site_url('portal/kb/' . $a['id']) ?>" class="text-left bg-white border border-line rounded-xl shadow-card p-4 hover:border-brand-100 transition block">
      <span class="text-[11px] font-semibold uppercase tracking-[.09em] text-faint"><?= esc($a['category']) ?></span>
      <h3 class="font-display text-[16px] font-semibold mt-1.5 leading-snug"><?= esc($a['title']) ?></h3>
      <p class="font-mono text-[12px] text-faint mt-2"><?= esc(lang('Portal.kb.stats', ['views' => number_format((int) $a['views']), 'helpful' => (int) $a['up_votes']])) ?></p></a>
    <?php endforeach ?>
  </div>
</div>
<?= $this->endSection() ?>
