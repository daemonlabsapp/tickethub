<?= $this->extend('layouts/agent') ?>
<?= $this->section('content') ?>

<?php
  helper('i18n');
  $owner     = $users[(int) $c['owner_id']] ?? null;
  $approvals = json_decode($c['approvals'] ?? '[]', true) ?: [];
  $stateCls  = TH_CHANGE_STATE[$c['state']] ?? 'bg-canvas text-muted border-line';
  $base      = site_url('app/changes/' . $c['id']);
  $canGo     = static fn (string $to): bool => in_array($to, $transitions, true);
  $stateBtn  = static function (string $to, string $label, string $cls, string $ic = '', string $confirm = '') use ($base): string {
      return '<form method="post" action="' . $base . '/state"' . ($confirm ? ' data-confirm="' . esc($confirm, 'attr') . '" data-confirm-label="' . esc($label, 'attr') . '"' : '') . '>' . csrf_field()
          . '<input type="hidden" name="to" value="' . esc($to, 'attr') . '">'
          . '<button type="submit" class="inline-flex items-center gap-1.5 h-9 px-3.5 rounded-lg text-[13px] font-semibold ' . $cls . '">' . ($ic ? th_icon($ic, 'w-3.5 h-3.5') : '') . $label . '</button></form>';
  };
?>
<div class="p-5 max-w-[1100px] mx-auto fade-in">
  <a href="<?= site_url('app/changes') ?>" class="inline-flex items-center gap-1 text-[12px] text-muted hover:text-ink mb-3"><?= th_icon('back', 'w-3.5 h-3.5') ?> <?= lang('Changes.show.back') ?></a>

  <div class="bg-white border border-line rounded-xl shadow-card p-5 mb-4">
    <div class="flex flex-wrap items-center gap-2">
      <span class="font-mono text-[12px] text-faint"><?= esc($c['code']) ?></span>
      <span class="inline-flex items-center h-[20px] px-2 rounded-sm border text-[11px] font-semibold <?= $stateCls ?>"><?= esc(th_t('Common.changeState.' . $c['state'], $c['state'])) ?></span>
      <span class="inline-flex items-center h-[20px] px-2 rounded-sm border text-[11px] font-semibold <?= TH_RISK[$c['risk']] ?? 'bg-canvas text-muted border-line' ?>"><?= esc(lang('Changes.riskChip', [th_t('Changes.risk.' . $c['risk'], $c['risk'])])) ?></span>
      <span class="text-[12px] text-muted"><?= esc(th_t('Changes.type.' . $c['type'], $c['type'])) ?></span>
      <?php if ($canManage): ?>
      <span class="ml-auto flex items-center gap-2">
        <?= th_btn(esc(lang('Common.btn.edit')), 'type="button" data-modal="editChange"', 'ghost', 'edit') ?>
        <?php /* Delete sits behind "More" (closed on outside click by app.js, composer section). */ ?>
        <details data-menu class="relative">
          <summary class="list-none [&::-webkit-details-marker]:hidden inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border border-line bg-white text-[13px] font-medium text-ink-500 hover:bg-canvas cursor-pointer transition"><?= lang('Changes.list.more') ?><?= th_icon('down', 'w-3.5 h-3.5') ?></summary>
          <div class="absolute right-0 top-9 z-30 w-[190px] bg-white border border-line rounded-xl shadow-pop p-1">
            <form method="post" action="<?= $base ?>/delete" data-confirm="<?= esc(lang('Changes.action.deleteConfirm', [$c['code']]), 'attr') ?>" data-confirm-label="<?= esc(lang('Common.btn.delete'), 'attr') ?>" data-confirm-title="<?= esc(lang('Changes.action.deleteTitle'), 'attr') ?>">
              <?= csrf_field() ?>
              <button type="submit" class="w-full flex items-center gap-2.5 h-9 px-2.5 rounded-lg hover:bg-alert-50 text-[13px] text-alert text-left"><?= th_icon('trash', 'w-4 h-4') ?><?= lang('Changes.action.delete') ?></button>
            </form>
          </div>
        </details>
      </span>
      <?php endif ?>
    </div>
    <h1 class="font-display text-[24px] font-semibold mt-2 leading-snug"><?= esc($c['title']) ?></h1>
    <div class="flex flex-wrap items-center gap-2 mt-2 text-[13px] text-muted">
      <?= th_avatar($owner, 22) ?><?= esc($owner['name'] ?? '—') ?>
      <span class="text-line">·</span><?= esc(lang('Changes.show.window', [th_date($c['window_at'])])) ?>
      <span class="text-line">·</span><?= esc($c['duration']) ?>
    </div>

    <?php if ($canManage): ?>
    <div class="flex flex-wrap gap-2 mt-4 pt-4 border-t border-line">
      <?php if ($c['state'] === 'Awaiting approval'): ?>
        <?php if ((int) $c['owner_id'] === (int) $me['id']): ?>
          <span class="inline-flex items-center text-[13px] text-muted"><?= lang('Changes.action.ownChange') ?></span>
        <?php else: ?>
        <form method="post" action="<?= $base ?>/approve"><?= csrf_field() ?>
          <button type="submit" class="inline-flex items-center gap-1.5 h-9 px-3.5 rounded-lg bg-brand hover:bg-brand-600 text-white text-[13px] font-semibold"><?= th_icon('check', 'w-3.5 h-3.5') ?><?= lang('Changes.action.approve') ?></button></form>
        <form method="post" action="<?= $base ?>/reject" data-confirm="<?= esc(lang('Changes.action.rejectConfirm', [$c['code']]), 'attr') ?>" data-confirm-label="<?= esc(lang('Changes.action.reject'), 'attr') ?>" data-confirm-title="<?= esc(lang('Changes.action.rejectTitle'), 'attr') ?>"><?= csrf_field() ?>
          <button type="submit" class="inline-flex items-center gap-1.5 h-9 px-3.5 rounded-lg border border-alert-100 bg-white text-alert text-[13px] font-medium hover:bg-alert-50"><?= th_icon('x', 'w-3.5 h-3.5') ?><?= lang('Changes.action.reject') ?></button></form>
        <?php endif ?>
      <?php endif ?>
      <?php if ($canGo('In progress')): ?>
        <?= $stateBtn('In progress', esc(lang('Changes.action.start')), 'bg-brand hover:bg-brand-600 text-white', 'play') ?>
      <?php endif ?>
      <?php if ($canGo('Completed')): ?>
        <?= $stateBtn('Completed', esc(lang('Changes.action.complete')), 'bg-brand hover:bg-brand-600 text-white', 'check') ?>
      <?php endif ?>
      <?php if ($canGo('Awaiting approval')): ?>
        <?= $stateBtn('Awaiting approval', esc(lang('Changes.action.resubmit')), 'bg-brand hover:bg-brand-600 text-white', 'refresh') ?>
      <?php endif ?>
      <?php if ($canGo('Cancelled')): ?>
        <?= $stateBtn('Cancelled', esc(lang('Changes.action.cancel')), 'border border-line bg-white text-ink-500 hover:bg-canvas font-medium', 'x', lang('Changes.action.cancelConfirm', [$c['code']])) ?>
      <?php endif ?>
      <?php if (! $transitions && $c['state'] !== 'Awaiting approval'): ?>
        <span class="text-[13px] text-muted"><?= esc(lang('Changes.action.noFurther', ['state' => mb_strtolower(th_t('Common.changeState.' . $c['state'], $c['state']))])) ?></span>
      <?php endif ?>
    </div>
    <?php endif ?>
  </div>

  <div class="grid lg:grid-cols-2 gap-4 mb-4">
    <?= th_card(th_card_head(esc(lang('Changes.show.plan'))) . '<div class="p-4 text-[13px] text-ink-500 leading-relaxed whitespace-pre-line">' . esc($c['plan'] ?: '—') . '</div>') ?>
    <?= th_card(th_card_head(esc(lang('Changes.show.backout'))) . '<div class="p-4 text-[13px] text-ink-500 leading-relaxed whitespace-pre-line">' . esc($c['backout'] ?: '—') . '</div>') ?>
  </div>

  <div class="grid lg:grid-cols-2 gap-4 mb-4">
    <?= th_card(th_card_head(esc(lang('Changes.show.impact'))) . '<div class="p-4 text-[13px] text-ink-500 leading-relaxed">' . esc($c['impact'] ?: '—') . '</div>') ?>
    <?php
      $rows = '';
      foreach ($approvals as $ap) {
          $by     = $users[(int) ($ap['by'] ?? 0)] ?? null;
          $status = (string) ($ap['status'] ?? 'Pending');
          $tone   = $status === 'Approved' ? 'text-brand' : ($status === 'Rejected' ? 'text-alert' : 'text-signal-text');
          $when   = ! empty($ap['decided_at']) ? th_date($ap['decided_at']) : (! empty($ap['requested_at']) ? lang('Changes.show.requested', [th_rel($ap['requested_at'])]) : '');
          $rows .= '<div class="flex items-center gap-2.5 px-4 py-2.5 border-b border-line last:border-0">'
              . th_avatar($by, 24)
              . '<span class="min-w-0 flex-1"><span class="block text-[13px] text-ink-500 truncate">' . esc($by['name'] ?? '—') . '</span>'
              . ($when ? '<span class="block font-mono text-[11px] text-faint">' . esc($when) . '</span>' : '') . '</span>'
              . '<span class="text-[13px] font-medium ' . $tone . '">' . esc(th_t('Changes.approvalStatus.' . $status, $status)) . '</span></div>';
      }
      if (! $rows) {
          $rows = '<p class="px-4 py-6 text-[13px] text-muted text-center">' . esc(lang('Changes.show.noApprovers')) . '</p>';
      }
      echo th_card(th_card_head(esc(lang('Changes.show.approvals', [count($approvals)]))) . '<div>' . $rows . '</div>');
    ?>
  </div>

  <?php
    $rows = '';
    foreach ($linked as $t) {
        $rows .= '<div class="flex items-center gap-3 px-4 py-2.5 border-b border-line last:border-0 row-hover">'
            . '<i class="led ' . (TH_PRIORITY[$t['priority']]['dot'] ?? 'bg-dot-low') . '"></i>'
            . '<a href="' . site_url('app/tickets/' . $t['code']) . '" class="flex items-center gap-3 min-w-0 flex-1">'
            . '<span class="font-mono text-[11px] text-faint w-[70px]">' . esc($t['code']) . '</span>'
            . '<span class="text-[13px] text-ink truncate flex-1">' . esc($t['subject']) . '</span></a>'
            . th_status_chip($t['status'])
            . '<form method="post" action="' . $base . '/unlink/' . $t['id'] . '">' . csrf_field()
            . '<button type="submit" class="w-7 h-7 grid place-items-center rounded-md text-faint hover:text-alert hover:bg-alert-50" title="' . esc(lang('Changes.show.unlink'), 'attr') . '" aria-label="' . esc(lang('Changes.show.unlinkCode', [$t['code']]), 'attr') . '">' . th_icon('x', 'w-3.5 h-3.5') . '</button></form>'
            . '</div>';
    }
    if (! $rows) {
        $rows = '<p class="px-4 py-6 text-[13px] text-muted text-center">' . esc(lang('Changes.show.noLinked')) . '</p>';
    }
    $linkForm = '<form method="post" action="' . $base . '/link" class="flex items-center gap-1.5">' . csrf_field()
        . '<input name="code" required placeholder="INC-2101" aria-label="' . esc(lang('Changes.show.codeLabel'), 'attr') . '" class="h-8 w-[120px] px-2.5 rounded-lg border border-line text-[13px] font-mono placeholder:text-faint focus:border-brand">'
        . th_btn(esc(lang('Changes.show.link')), 'type="submit"', 'brand', 'link') . '</form>';
    echo th_card(th_card_head(esc(lang('Changes.show.linked', [count($linked)])), $linkForm) . '<div>' . $rows . '</div>');
  ?>
</div>
<?= $this->endSection() ?>

<?= $this->section('modals') ?>
<template id="tpl-editChange">
  <form method="post" action="<?= $base ?>" data-modal-title="<?= esc(lang('Changes.list.editCode', [$c['code']]), 'attr') ?>" data-modal-width="max-w-xl" data-submit="<?= esc(lang('Common.btn.save'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <div class="sm:col-span-2"><label for="m-editChange-title" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.title') ?><span class="text-alert"> *</span></label>
        <input id="m-editChange-title" name="title" required value="<?= esc($c['title'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div><label for="m-editChange-risk" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.risk') ?></label>
        <select id="m-editChange-risk" name="risk" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <?php foreach (array_keys(TH_RISK) as $r): ?><option value="<?= esc($r, 'attr') ?>" <?= $c['risk'] === $r ? 'selected' : '' ?>><?= esc(th_t('Changes.risk.' . $r, $r)) ?></option><?php endforeach ?>
        </select></div>
      <div><label for="m-editChange-type" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.type') ?></label>
        <select id="m-editChange-type" name="type" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <?php foreach (['Standard', 'Normal', 'Emergency'] as $ct): ?><option value="<?= $ct ?>" <?= $c['type'] === $ct ? 'selected' : '' ?>><?= esc(th_t('Changes.type.' . $ct, $ct)) ?></option><?php endforeach ?>
        </select></div>
      <div><label for="m-editChange-window_at" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.window') ?></label>
        <input id="m-editChange-window_at" name="window_at" type="datetime-local" value="<?= date('Y-m-d\TH:i', strtotime($c['window_at'])) ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] font-mono focus:border-brand"></div>
      <div><label for="m-editChange-duration" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.duration') ?></label>
        <input id="m-editChange-duration" name="duration" value="<?= esc($c['duration'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div class="sm:col-span-2"><label for="m-editChange-impact" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.impact') ?></label>
        <input id="m-editChange-impact" name="impact" value="<?= esc($c['impact'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div class="sm:col-span-2"><label for="m-editChange-plan" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.plan') ?></label>
        <textarea id="m-editChange-plan" name="plan" rows="4" class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] leading-relaxed focus:border-brand"><?= esc($c['plan']) ?></textarea></div>
      <div class="sm:col-span-2"><label for="m-editChange-backout" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.backout') ?></label>
        <textarea id="m-editChange-backout" name="backout" rows="3" class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] leading-relaxed focus:border-brand"><?= esc($c['backout']) ?></textarea></div>
    </div>
  </form>
</template>
<?= $this->endSection() ?>
