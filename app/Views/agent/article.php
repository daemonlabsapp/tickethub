<?= $this->extend('layouts/agent') ?>
<?= $this->section('content') ?>

<?php helper('i18n'); $author = $users[(int) $a['author_id']] ?? null; $tags = json_decode($a['tags'] ?? '[]', true) ?: []; ?>
<div class="p-5 max-w-[860px] mx-auto fade-in">
  <a href="<?= site_url('app/kb') ?>" class="inline-flex items-center gap-1 text-[12px] text-muted hover:text-ink mb-3"><?= th_icon('back', 'w-3.5 h-3.5') ?> <?= lang('Kb.article.back') ?></a>
  <section class="bg-white border border-line rounded-xl shadow-card">
    <article class="p-6">
      <div class="flex items-center gap-2 text-[11px] font-semibold uppercase tracking-[.09em] text-faint mb-2"><?= esc($a['category']) ?>
        <?php if ($a['status'] === 'Draft'): ?><span class="px-1.5 rounded-sm bg-signal-50 text-signal-text"><?= lang('Kb.list.draft') ?></span><?php endif ?></div>
      <h1 class="font-display text-[24px] font-semibold leading-tight"><?= esc($a['title']) ?></h1>
      <div class="flex items-center gap-3 mt-3 pb-4 border-b border-line text-[12px] text-muted">
        <?= th_avatar($author, 24) ?><span><?= esc($author['name'] ?? '—') ?></span><span class="text-line">·</span>
        <span><?= esc(lang('Kb.article.updated', [th_rel($a['updated_at'])])) ?></span><span class="text-line">·</span><span class="font-mono"><?= esc(lang('Kb.list.views', [(int) $a['views']])) ?></span>
        <div class="ml-auto flex gap-2">
          <?php // Copies the portal link: that is the one requesters can open. ?>
          <?= th_btn(esc(lang('Kb.article.share')), 'type="button" data-copy="' . esc(site_url('portal/kb/' . $a['id']), 'attr') . '" title="' . esc(lang('Kb.article.copyTitle'), 'attr') . '"', 'ghost', 'link') ?>
          <?= th_btn(esc(lang('Common.btn.edit')), 'type="button" data-modal="editArticle"', 'ghost', 'edit') ?>
          <form method="post" action="<?= site_url('app/kb/' . $a['id'] . '/delete') ?>" data-confirm="<?= esc(lang('Kb.article.deleteConfirm', [$a['title']]), 'attr') ?>" data-confirm-label="<?= esc(lang('Common.btn.delete'), 'attr') ?>">
            <?= csrf_field() ?><?= th_btn(esc(lang('Common.btn.delete')), 'type="submit"', 'danger', 'trash') ?></form>
        </div>
      </div>
      <div class="prose-kb mt-4 text-[14px]"><?= th_sanitize_html((string) $a['body']) /* sanitised on save too; again here so no other writer can slip markup in */ ?></div>
      <?php if ($tags): ?><div class="flex flex-wrap gap-1.5 mt-6"><?= implode('', array_map('th_tag_pill', $tags)) ?></div><?php endif ?>
      <div class="mt-6 pt-4 border-t border-line flex flex-wrap items-center gap-3">
        <span class="text-[13px] text-muted"><?= lang('Kb.article.solved') ?></span>
        <form method="post" action="<?= site_url('app/kb/' . $a['id'] . '/vote') ?>"><?= csrf_field() ?><input type="hidden" name="vote" value="up">
          <button type="submit" aria-label="<?= esc(lang('Kb.article.yesLabel', [(int) $a['up_votes']]), 'attr') ?>" class="inline-flex items-center gap-1.5 h-8 px-3 rounded-lg border border-line text-[13px] hover:bg-brand-50 hover:border-brand-100 hover:text-brand"><?= th_icon('check', 'w-3.5 h-3.5') ?> <?= lang('Kb.article.yes') ?> <span class="font-mono text-faint"><?= (int) $a['up_votes'] ?></span></button></form>
        <form method="post" action="<?= site_url('app/kb/' . $a['id'] . '/vote') ?>"><?= csrf_field() ?><input type="hidden" name="vote" value="down">
          <button type="submit" aria-label="<?= esc(lang('Kb.article.noLabel', [(int) $a['down_votes']]), 'attr') ?>" class="inline-flex items-center gap-1.5 h-8 px-3 rounded-lg border border-line text-[13px] hover:bg-alert-50 hover:border-alert-100 hover:text-alert"><?= th_icon('x', 'w-3.5 h-3.5') ?> <?= lang('Kb.article.no') ?> <span class="font-mono text-faint"><?= (int) $a['down_votes'] ?></span></button></form>
      </div>
    </article>
  </section>
  <?php if ($related): ?>
  <div class="mt-4">
    <h2 class="font-display text-[14px] font-semibold mb-2"><?= esc(lang('Kb.article.moreIn', [$a['category']])) ?></h2>
    <div class="grid sm:grid-cols-3 gap-3">
      <?php foreach ($related as $r): ?>
      <a href="<?= site_url('app/kb/' . $r['id']) ?>" class="text-left bg-white border border-line rounded-xl p-3 hover:border-[#CBD1DC]">
        <div class="text-[13px] font-medium leading-snug"><?= esc($r['title']) ?></div>
        <div class="font-mono text-[11px] text-faint mt-1.5"><?= esc(lang('Kb.article.foundHelpful', [(int) $r['up_votes']])) ?></div></a>
      <?php endforeach ?>
    </div>
  </div>
  <?php endif ?>
</div>
<?= $this->endSection() ?>

<?= $this->section('modals') ?>
<template id="tpl-editArticle">
  <form method="post" action="<?= site_url('app/kb/' . $a['id'] . '/update') ?>" data-modal-title="<?= esc(lang('Kb.article.editTitle'), 'attr') ?>" data-modal-width="max-w-2xl" data-submit="<?= esc(lang('Kb.new.submit'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <div class="sm:col-span-2"><label for="ea-title" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Kb.field.title') ?><span class="text-alert"> *</span></label>
        <input id="ea-title" name="title" required value="<?= esc($a['title'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div><label for="ea-category" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Kb.field.category') ?></label>
        <input id="ea-category" name="category" value="<?= esc($a['category'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div><label for="ea-status" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Kb.field.status') ?></label>
        <select id="ea-status" name="status" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <option value="Draft" <?= $a['status'] === 'Draft' ? 'selected' : '' ?>><?= lang('Kb.status.Draft') ?></option>
          <option value="Published" <?= $a['status'] === 'Published' ? 'selected' : '' ?>><?= lang('Kb.status.Published') ?></option>
        </select></div>
      <div class="sm:col-span-2"><label for="ea-body" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Kb.field.bodyHtml') ?><span class="text-alert"> *</span></label>
        <textarea id="ea-body" name="body" rows="14" required class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] font-mono leading-relaxed focus:border-brand"><?= esc($a['body']) ?></textarea>
        <p class="text-[12px] text-faint mt-1"><?= lang('Kb.field.bodyHint', ['h2' => '<code class="font-mono">&lt;h2&gt;</code>', 'p' => '<code class="font-mono">&lt;p&gt;</code>', 'list' => '<code class="font-mono">&lt;ul&gt;&lt;li&gt;</code>', 'code' => '<code class="font-mono">&lt;code&gt;</code>']) ?></p></div>
      <div class="sm:col-span-2"><label for="ea-tags" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Kb.field.tags') ?></label>
        <input id="ea-tags" name="tags" value="<?= esc(implode(', ', $tags), 'attr') ?>" placeholder="<?= esc(lang('Kb.field.tagsPlaceholder'), 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] placeholder:text-faint focus:border-brand"></div>
    </div>
  </form>
</template>
<?= $this->endSection() ?>
