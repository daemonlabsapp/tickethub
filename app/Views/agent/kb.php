<?= $this->extend('layouts/agent') ?>
<?= $this->section('content') ?>

<?php
helper('i18n');
$allArticles = $allArticles ?? $articles;
$q = $q ?? '';
$cats = array_merge(['All'], array_values(array_unique(array_column($allArticles, 'category'))));
$list = array_values(array_filter($articles, static fn ($a) => $cat === 'All' || $a['category'] === $cat));
$qs = static fn (string $c): string => http_build_query(array_filter(['cat' => $c === 'All' ? '' : $c, 'q' => $q]));
?>
<div class="p-5 max-w-[1400px] mx-auto fade-in">
  <div class="flex flex-wrap items-end justify-between gap-3 mb-5">
    <div>
      <h1 class="font-display text-[24px] font-semibold text-ink"><?= lang('Kb.list.title') ?></h1>
      <p class="text-[13px] text-muted mt-1"><?= lang('Kb.list.intro') ?></p>
    </div>
    <div class="flex items-center gap-2">
      <form method="get" action="<?= site_url('app/kb') ?>" class="relative">
        <?php if ($cat !== 'All'): ?><input type="hidden" name="cat" value="<?= esc($cat, 'attr') ?>"><?php endif ?>
        <span class="absolute left-2.5 top-1/2 -translate-y-1/2 text-faint"><?= th_icon('search', 'w-4 h-4') ?></span>
        <input type="search" name="q" value="<?= esc($q, 'attr') ?>" placeholder="<?= esc(lang('Kb.list.search'), 'attr') ?>" aria-label="<?= esc(lang('Kb.list.searchLabel'), 'attr') ?>" class="h-8 w-[220px] pl-8 pr-3 rounded-lg border border-line text-[13px] placeholder:text-faint focus:border-brand">
      </form>
      <?= th_btn(esc(lang('Kb.list.new')), 'data-modal="newArticle"', 'brand', 'plus') ?>
    </div>
  </div>

  <div class="grid lg:grid-cols-[190px_1fr] gap-4 items-start">
    <section class="bg-white border border-line rounded-xl shadow-card">
      <div class="p-2">
        <?php foreach ($cats as $c): $on = $cat === $c;
          $n = $c === 'All' ? count($allArticles) : count(array_filter($allArticles, static fn ($a) => $a['category'] === $c)); ?>
        <a href="<?= site_url('app/kb') . ($qs($c) ? '?' . $qs($c) : '') ?>" class="flex items-center justify-between w-full text-left h-8 px-2.5 rounded-lg text-[13px] font-medium transition
          <?= $on ? 'bg-emphasis text-on-emphasis' : 'text-muted hover:bg-canvas hover:text-ink' ?>"<?= $on ? ' aria-current="page"' : '' ?>>
          <?= esc($c === 'All' ? lang('Kb.list.all') : $c) ?><span class="font-mono text-[11px] <?= $on ? 'text-on-emphasis/70' : 'text-faint' ?>"><?= $n ?></span></a>
        <?php endforeach ?>
      </div>
    </section>
    <?php if (! $list): ?>
      <?= th_card(th_empty('book', $q !== '' ? lang('Kb.list.noMatchTitle', [$q]) : lang($allArticles ? 'Kb.list.emptyCatTitle' : 'Kb.list.emptyTitle'), $q !== '' ? lang('Kb.list.noMatchBody') : lang($allArticles ? 'Kb.list.emptyCatBody' : 'Kb.list.emptyBody'), $allArticles ? '' : th_btn(esc(lang('Kb.list.new')), 'data-modal="newArticle"', 'brand', 'plus'))) ?>
    <?php else: ?>
    <div class="grid md:grid-cols-2 gap-3">
      <?php foreach ($list as $a): ?>
      <a href="<?= site_url('app/kb/' . $a['id']) ?>" class="text-left bg-white border border-line rounded-xl shadow-card p-4 hover:border-[#CBD1DC] transition">
        <div class="flex items-center gap-2 mb-2">
          <span class="text-[11px] font-semibold uppercase tracking-[.09em] text-faint"><?= esc($a['category']) ?></span>
          <?php if ($a['status'] === 'Draft'): ?><span class="inline-flex items-center h-[18px] px-1.5 rounded-sm bg-signal-50 text-signal-text text-[11px] font-bold uppercase"><?= lang('Kb.list.draft') ?></span><?php endif ?>
        </div>
        <h3 class="font-display text-[16px] font-semibold text-ink leading-snug"><?= esc($a['title']) ?></h3>
        <div class="flex items-center gap-3 mt-3 text-[12px] text-faint font-mono">
          <span><?= esc(lang('Kb.list.views', [(int) $a['views']])) ?></span><span><?= esc(lang('Kb.list.helpful', [(int) $a['up_votes']])) ?></span><span><?= th_rel($a['updated_at']) ?></span>
        </div>
      </a>
      <?php endforeach ?>
    </div>
    <?php endif ?>
  </div>
</div>
<?= $this->endSection() ?>

<?= $this->section('modals') ?>
<template id="tpl-newArticle">
  <form method="post" action="<?= site_url('app/kb') ?>" data-modal-title="<?= esc(lang('Kb.new.title'), 'attr') ?>" data-modal-width="max-w-xl" data-submit="<?= esc(lang('Kb.new.submit'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <div class="sm:col-span-2"><label for="na-title" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Kb.field.title') ?><span class="text-alert"> *</span></label>
        <input id="na-title" name="title" required placeholder="<?= esc(lang('Kb.field.titlePlaceholder'), 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div><label for="na-category" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Kb.field.category') ?></label>
        <select id="na-category" name="category" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <?php foreach (array_slice($cats, 1) as $c): ?><option><?= esc($c) ?></option><?php endforeach ?>
        </select></div>
      <div><label for="na-status" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Kb.field.status') ?></label>
        <select id="na-status" name="status" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]"><option value="Draft"><?= lang('Kb.status.Draft') ?></option><option value="Published"><?= lang('Kb.status.Published') ?></option></select></div>
      <div class="sm:col-span-2"><label for="na-body" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Kb.field.body') ?><span class="text-alert"> *</span></label>
        <textarea id="na-body" name="body" rows="7" required placeholder="<?= esc(lang('Kb.field.bodyPlaceholder'), 'attr') ?>" class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] leading-relaxed focus:border-brand"></textarea></div>
      <div class="sm:col-span-2"><label for="na-tags" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Kb.field.tags') ?></label>
        <input id="na-tags" name="tags" placeholder="<?= esc(lang('Kb.field.tagsPlaceholder'), 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] placeholder:text-faint focus:border-brand"></div>
    </div>
  </form>
</template>
<?= $this->endSection() ?>
