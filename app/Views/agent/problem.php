<?= $this->extend('layouts/agent') ?>
<?= $this->section('content') ?>

<?php helper('i18n'); $owner = $users[(int) $p['owner_id']] ?? null; ?>
<div class="p-5 max-w-[1100px] mx-auto fade-in">
  <a href="<?= site_url('app/problems') ?>" class="inline-flex items-center gap-1 text-[12px] text-muted hover:text-ink mb-3"><?= th_icon('back', 'w-3.5 h-3.5') ?> <?= lang('Problems.show.back') ?></a>

  <div class="bg-white border border-line rounded-xl shadow-card p-5 mb-4">
    <div class="flex flex-wrap items-center gap-2">
      <span class="font-mono text-[12px] text-faint"><?= esc($p['code']) ?></span>
      <span class="inline-flex items-center h-[20px] px-2 rounded-sm border text-[11px] font-semibold <?= TH_PROBLEM_STATUS[$p['status']] ?? 'bg-canvas text-muted border-line' ?>"><?= esc(th_t('Common.problemStatus.' . $p['status'], $p['status'])) ?></span>
      <?= th_priority_tag($p['priority']) ?>
      <span class="ml-auto flex items-center gap-2">
        <?= th_btn(esc(lang('Common.btn.edit')), 'type="button" data-modal="editProblem"', 'ghost', 'edit') ?>
        <?php if (! empty($canManage)): ?>
        <form method="post" action="<?= site_url('app/problems/' . $p['id'] . '/delete') ?>" data-confirm="<?= esc(lang('Problems.show.deleteConfirm', ['code' => $p['code']]), 'attr') ?>" data-confirm-label="<?= esc(lang('Common.btn.delete'), 'attr') ?>">
          <?= csrf_field() ?><?= th_btn(esc(lang('Common.btn.delete')), 'type="submit"', 'danger', 'trash') ?>
        </form>
        <?php endif ?>
      </span>
    </div>
    <h1 class="font-display text-[24px] font-semibold mt-2 leading-snug"><?= esc($p['title']) ?></h1>
    <div class="flex items-center gap-2 mt-2 text-[13px] text-muted">
      <?= th_avatar($owner, 22) ?><?= esc($owner['name'] ?? '—') ?>
      <span class="text-line">·</span><?= esc(lang('Problems.list.opened', [th_rel($p['opened_at'])])) ?>
    </div>
    <div class="grid sm:grid-cols-2 gap-3 mt-4">
      <div class="rounded-lg bg-canvas border border-line p-3">
        <div class="text-[11px] uppercase tracking-[.09em] text-faint mb-1"><?= lang('Problems.field.rootCause') ?></div>
        <p class="text-[13px] text-ink-500 leading-relaxed"><?= esc($p['cause']) ?></p></div>
      <div class="rounded-lg bg-canvas border border-line p-3">
        <div class="text-[11px] uppercase tracking-[.09em] text-faint mb-1"><?= lang('Problems.field.workaround') ?></div>
        <p class="text-[13px] text-ink-500 leading-relaxed"><?= esc($p['workaround']) ?></p>
        <?php if (! empty($article)): ?>
        <a href="<?= site_url('app/kb/' . $article['id']) ?>" class="inline-flex items-center gap-1.5 mt-2 text-[13px] text-brand font-medium hover:underline"><?= th_icon('book', 'w-3.5 h-3.5') ?><?= esc($article['title']) ?><?= $article['status'] !== 'Published' ? ' <span class="text-signal-text">' . esc(lang('Problems.show.draft')) . '</span>' : '' ?></a>
        <?php endif ?></div>
    </div>
  </div>

  <?php
    $rows = '';
    foreach ($linked as $t) {
        $rows .= '<div class="flex items-center gap-3 px-4 py-2.5 border-b border-line last:border-0 row-hover">'
            . '<i class="led ' . TH_PRIORITY[$t['priority']]['dot'] . '"></i>'
            . '<a href="' . site_url('app/tickets/' . $t['code']) . '" class="flex items-center gap-3 min-w-0 flex-1">'
            . '<span class="font-mono text-[11px] text-faint w-[70px]">' . esc($t['code']) . '</span>'
            . '<span class="text-[13px] text-ink truncate flex-1">' . esc($t['subject']) . '</span></a>'
            . th_status_chip($t['status'])
            . '<form method="post" action="' . site_url('app/problems/' . $p['id'] . '/unlink/' . $t['id']) . '">' . csrf_field()
            . '<button type="submit" class="w-7 h-7 grid place-items-center rounded-md text-faint hover:text-alert hover:bg-alert-50" title="' . esc(lang('Problems.show.unlink'), 'attr') . '" aria-label="' . esc(lang('Problems.show.unlinkCode', [$t['code']]), 'attr') . '">' . th_icon('x', 'w-3.5 h-3.5') . '</button></form>'
            . '</div>';
    }
    if (! $rows) {
        $rows = '<p class="px-4 py-6 text-[13px] text-muted text-center">' . esc(lang('Problems.show.noLinked')) . '</p>';
    }
    $linkBtn = th_btn(esc(lang('Problems.show.linkIncidents')), 'data-fetch-modal="' . site_url('app/problems/' . $p['id'] . '/link-search') . '"', 'brand', 'link');
    echo th_card(th_card_head(esc(lang('Problems.show.linkedTitle', [count($linked)])), $linkBtn) . '<div>' . $rows . '</div>');
  ?>
</div>
<?= $this->endSection() ?>

<?= $this->section('modals') ?>
<template id="tpl-editProblem">
  <form method="post" action="<?= site_url('app/problems/' . $p['id']) ?>" data-modal-title="<?= esc(lang('Problems.edit.title', [$p['code']]), 'attr') ?>" data-modal-width="max-w-xl" data-submit="<?= esc(lang('Common.btn.save'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <div class="sm:col-span-2"><label for="m-editProblem-title" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Problems.field.title') ?><span class="text-alert"> *</span></label>
        <input id="m-editProblem-title" name="title" required value="<?= esc($p['title'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div><label for="m-editProblem-status" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Problems.field.status') ?></label>
        <select id="m-editProblem-status" name="status" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <?php foreach (\App\Controllers\ProblemsController::STATUSES as $s): ?><option value="<?= esc($s, 'attr') ?>" <?= $p['status'] === $s ? 'selected' : '' ?>><?= esc(th_t('Common.problemStatus.' . $s, $s)) ?></option><?php endforeach ?>
        </select></div>
      <div><label for="m-editProblem-priority" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Problems.field.priority') ?></label>
        <select id="m-editProblem-priority" name="priority" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <?php foreach (['Urgent', 'High', 'Medium', 'Low'] as $s): ?><option value="<?= $s ?>" <?= $p['priority'] === $s ? 'selected' : '' ?>><?= esc(th_t('Common.priority.' . $s, $s)) ?></option><?php endforeach ?>
        </select></div>
      <div class="sm:col-span-2"><label for="m-editProblem-owner_id" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Problems.field.owner') ?></label>
        <select id="m-editProblem-owner_id" name="owner_id" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <?php /* Inactive agents are hidden, except the current owner (so saving the form never silently reassigns it). */
                foreach ($agents as $a): if ((int) $a['active'] || (int) $p['owner_id'] === (int) $a['id']): ?><option value="<?= $a['id'] ?>" <?= (int) $p['owner_id'] === (int) $a['id'] ? 'selected' : '' ?>><?= (int) $a['active'] ? esc($a['name']) : esc(lang('Problems.edit.inactive', [$a['name']])) ?></option><?php endif; endforeach ?>
        </select></div>
      <div class="sm:col-span-2"><label for="m-editProblem-cause" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Problems.field.rootCause') ?></label>
        <textarea id="m-editProblem-cause" name="cause" rows="3" class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] leading-relaxed focus:border-brand"><?= esc($p['cause']) ?></textarea></div>
      <div class="sm:col-span-2"><label for="m-editProblem-workaround" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Problems.field.workaround') ?></label>
        <textarea id="m-editProblem-workaround" name="workaround" rows="3" class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] leading-relaxed focus:border-brand"><?= esc($p['workaround']) ?></textarea></div>
      <div class="sm:col-span-2"><label for="m-editProblem-kb_article_id" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Problems.field.article') ?></label>
        <select id="m-editProblem-kb_article_id" name="kb_article_id" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <option value=""><?= lang('Problems.edit.none') ?></option>
          <?php foreach ($articles as $ar): ?><option value="<?= $ar['id'] ?>" <?= (int) ($p['kb_article_id'] ?? 0) === (int) $ar['id'] ? 'selected' : '' ?>><?= esc($ar['title']) ?> — <?= esc($ar['category']) ?></option><?php endforeach ?>
        </select>
        <p class="text-[12px] text-faint mt-1"><?= lang('Problems.edit.kbHint') ?></p></div>
    </div>
  </form>
</template>
<?= $this->endSection() ?>
