<?= $this->extend('layouts/agent') ?>
<?= $this->section('content') ?>

<?php
helper('i18n');
$now = time();
$awaiting = count(array_filter($changes, static fn ($c) => $c['state'] === 'Awaiting approval'));
// "Scheduled" only counts windows that actually fall in the next two weeks.
$scheduled = count(array_filter($changes, static function ($c) use ($now) {
    $w = strtotime($c['window_at']);

    return $c['state'] === 'Scheduled' && $w >= $now && $w < $now + 14 * 86400;
}));
$inProgress = count(array_filter($changes, static fn ($c) => $c['state'] === 'In progress'));
// Success rate over changes whose window fell in the last 90 days and that reached an outcome.
$recent    = array_filter($changes, static fn ($c) => strtotime($c['window_at']) >= $now - 90 * 86400 && strtotime($c['window_at']) <= $now);
$completed = count(array_filter($recent, static fn ($c) => $c['state'] === 'Completed'));
$closedN   = count(array_filter($recent, static fn ($c) => in_array($c['state'], ['Completed', 'Rejected', 'Cancelled'], true)));
$successPct = $closedN ? (int) round($completed / $closedN * 100) . '%' : '—';
$canManage = $canManage ?? false;
?>
<div class="p-5 max-w-[1400px] mx-auto fade-in">
  <div class="flex flex-wrap items-end justify-between gap-3 mb-5">
    <div>
      <h1 class="font-display text-[24px] font-semibold text-ink"><?= lang('Changes.list.title') ?></h1>
      <p class="text-[13px] text-muted mt-1"><?= lang('Changes.list.intro') ?></p>
    </div>
    <?= th_btn(esc(lang('Changes.list.raise')), 'data-modal="newChange"', 'brand', 'plus') ?>
  </div>

  <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4">
    <?= th_kpi(esc(lang('Changes.kpi.awaiting')), $awaiting, esc(lang('Changes.kpi.awaitingSub')), 'signal') ?>
    <?= th_kpi(esc(lang('Changes.kpi.scheduled')), $scheduled, esc(lang('Changes.kpi.scheduledSub'))) ?>
    <?= th_kpi(esc(lang('Changes.kpi.inProgress')), $inProgress, esc(lang('Changes.kpi.inProgressSub')), 'brand') ?>
    <?= th_kpi(esc(lang('Changes.kpi.success')), $successPct, esc($closedN ? lang('Changes.kpi.successSub', ['completed' => $completed, 'closed' => $closedN]) : lang('Changes.kpi.successNone')), 'brand') ?>
  </div>

  <?php if (! $changes): ?>
    <?= th_card(th_empty('branch', lang('Changes.list.emptyTitle'), lang('Changes.list.emptyBody'), th_btn(esc(lang('Changes.list.raise')), 'data-modal="newChange"', 'brand', 'plus'))) ?>
  <?php endif ?>
  <div class="space-y-3">
    <?php foreach ($changes as $c):
      $windowTs = strtotime($c['window_at']);
      $future = $windowTs > time();
      $approvals = json_decode($c['approvals'] ?? '[]', true) ?: [];
    ?>
    <div class="bg-white border border-line rounded-xl shadow-card p-4">
      <div class="flex flex-wrap items-start gap-3">
        <div class="min-w-0 flex-1">
          <div class="flex flex-wrap items-center gap-2">
            <span class="font-mono text-[12px] text-faint"><?= esc($c['code']) ?></span>
            <span class="inline-flex items-center h-[20px] px-2 rounded-sm border text-[11px] font-semibold <?= TH_CHANGE_STATE[$c['state']] ?? 'bg-canvas text-muted border-line' ?>"><?= esc(th_t('Common.changeState.' . $c['state'], $c['state'])) ?></span>
            <span class="inline-flex items-center h-[20px] px-2 rounded-sm border text-[11px] font-semibold <?= TH_RISK[$c['risk']] ?? 'bg-canvas text-muted border-line' ?>"><?= esc(lang('Changes.riskChip', [th_t('Changes.risk.' . $c['risk'], $c['risk'])])) ?></span>
            <span class="text-[12px] text-faint"><?= esc(th_t('Changes.type.' . $c['type'], $c['type'])) ?></span>
          </div>
          <h3 class="font-display text-[16px] font-semibold text-ink mt-1.5"><?= esc($c['title']) ?></h3>
          <p class="text-[13px] text-muted mt-1 leading-relaxed"><?= esc($c['plan']) ?></p>
          <p class="text-[13px] text-muted mt-1"><span class="text-faint"><?= lang('Changes.list.backOut') ?></span> <?= esc($c['backout']) ?></p>
        </div>
        <div class="w-full sm:w-[210px] shrink-0 sm:border-l sm:border-line sm:pl-4 space-y-2">
          <div><div class="text-[11px] uppercase tracking-[.09em] text-faint"><?= lang('Changes.list.window') ?></div>
            <div class="font-mono text-[13px] text-ink"><?= th_date($c['window_at']) ?> · <?= esc($c['duration']) ?></div>
            <div class="text-[12px] <?= $future ? 'text-muted' : 'text-faint' ?>"><?= $future ? esc(lang('Common.time.in', [th_dur($windowTs - time())])) : th_rel($c['window_at']) ?></div></div>
          <div><div class="text-[11px] uppercase tracking-[.09em] text-faint"><?= lang('Changes.list.impact') ?></div>
            <div class="text-[13px] text-ink-500"><?= esc($c['impact']) ?></div></div>
          <div><div class="text-[11px] uppercase tracking-[.09em] text-faint mb-1"><?= lang('Changes.list.approvals') ?></div>
            <div class="space-y-1">
              <?php foreach ($approvals as $ap): $by = $users[(int) ($ap['by'] ?? 0)] ?? null; $st = (string) ($ap['status'] ?? 'Pending'); ?>
              <div class="flex items-center gap-1.5 text-[12px]" <?= ! empty($ap['decided_at']) ? 'title="' . esc(th_date($ap['decided_at']), 'attr') . '"' : '' ?>>
                <?= th_avatar($by, 20) ?><span class="text-ink-500 truncate flex-1"><?= esc($by['name'] ?? '—') ?></span>
                <span class="<?= $st === 'Approved' ? 'text-brand' : ($st === 'Rejected' ? 'text-alert' : 'text-signal-text') ?> font-medium"><?= esc(th_t('Changes.approvalStatus.' . $st, $st)) ?></span>
              </div>
              <?php endforeach ?>
            </div></div>
          <?php if ($canManage && $c['state'] === 'Awaiting approval' && (int) $c['owner_id'] !== (int) $me['id']): ?>
          <div class="flex gap-2 pt-1">
            <form method="post" action="<?= site_url('app/changes/' . $c['id'] . '/approve') ?>" class="flex-1"><?= csrf_field() ?>
              <button type="submit" class="w-full h-8 rounded-lg bg-brand text-white text-[13px] font-semibold hover:bg-brand-600"><?= lang('Changes.action.approve') ?></button></form>
            <form method="post" action="<?= site_url('app/changes/' . $c['id'] . '/reject') ?>"><?= csrf_field() ?>
              <button type="submit" class="h-8 px-2.5 rounded-lg border border-alert-100 text-alert text-[13px] font-medium hover:bg-alert-50"><?= lang('Changes.action.reject') ?></button></form>
          </div>
          <?php elseif ($canManage && $c['state'] === 'Scheduled'): ?>
          <form method="post" action="<?= site_url('app/changes/' . $c['id'] . '/state') ?>" class="pt-1"><?= csrf_field() ?>
            <input type="hidden" name="to" value="In progress">
            <button type="submit" class="w-full h-8 rounded-lg bg-brand text-white text-[13px] font-semibold hover:bg-brand-600"><?= lang('Changes.action.start') ?></button></form>
          <?php elseif ($canManage && $c['state'] === 'In progress'): ?>
          <form method="post" action="<?= site_url('app/changes/' . $c['id'] . '/state') ?>" class="pt-1"><?= csrf_field() ?>
            <input type="hidden" name="to" value="Completed">
            <button type="submit" class="w-full h-8 rounded-lg bg-brand text-white text-[13px] font-semibold hover:bg-brand-600"><?= lang('Changes.action.complete') ?></button></form>
          <?php endif ?>
          <div class="flex flex-col gap-1.5 pt-1">
            <a href="<?= site_url('app/changes/' . $c['id']) ?>" class="inline-flex items-center justify-center gap-1.5 h-8 px-2.5 rounded-lg border border-line bg-white text-[13px] font-medium text-ink-500 hover:bg-canvas transition"><?= th_icon('ext', 'w-3.5 h-3.5') ?><?= lang('Changes.list.open') ?></a>
            <?php if ($canManage): ?>
            <div class="flex gap-1.5">
              <div class="flex-1 *:w-full *:justify-center"><?= th_btn(esc(lang('Common.btn.edit')), 'type="button" data-modal="editChange-' . $c['id'] . '" aria-label="' . esc(lang('Changes.list.editCode', [$c['code']]), 'attr') . '"', 'ghost', 'edit') ?></div>
              <?php /* Delete sits behind "More" (closed on outside click by app.js, composer section). */ ?>
              <details data-menu class="relative">
                <summary class="list-none [&::-webkit-details-marker]:hidden inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border border-line bg-white text-[13px] font-medium text-ink-500 hover:bg-canvas cursor-pointer transition" aria-label="<?= esc(lang('Changes.list.moreFor', [$c['code']]), 'attr') ?>"><?= lang('Changes.list.more') ?><?= th_icon('down', 'w-3.5 h-3.5') ?></summary>
                <div class="absolute right-0 top-9 z-30 w-[190px] bg-white border border-line rounded-xl shadow-pop p-1">
                  <form method="post" action="<?= site_url('app/changes/' . $c['id'] . '/delete') ?>" data-confirm="<?= esc(lang('Changes.action.deleteConfirm', [$c['code']]), 'attr') ?>" data-confirm-label="<?= esc(lang('Common.btn.delete'), 'attr') ?>" data-confirm-title="<?= esc(lang('Changes.action.deleteTitle'), 'attr') ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="w-full flex items-center gap-2.5 h-9 px-2.5 rounded-lg hover:bg-alert-50 text-[13px] text-alert text-left"><?= th_icon('trash', 'w-4 h-4') ?><?= lang('Changes.action.delete') ?></button>
                  </form>
                </div>
              </details>
            </div>
            <?php endif ?>
          </div>
        </div>
      </div>
    </div>
    <?php endforeach ?>
  </div>
</div>
<?= $this->endSection() ?>

<?= $this->section('modals') ?>
<?php if ($canManage): foreach ($changes as $c): ?>
<template id="tpl-editChange-<?= $c['id'] ?>">
  <form method="post" action="<?= site_url('app/changes/' . $c['id']) ?>" data-modal-title="<?= esc(lang('Changes.list.editCode', [$c['code']]), 'attr') ?>" data-modal-width="max-w-xl" data-submit="<?= esc(lang('Common.btn.save'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <div class="sm:col-span-2"><label for="m-editChange-<?= $c['id'] ?>-title" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.title') ?><span class="text-alert"> *</span></label>
        <input id="m-editChange-<?= $c['id'] ?>-title" name="title" required value="<?= esc($c['title'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div><label for="m-editChange-<?= $c['id'] ?>-risk" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.risk') ?></label>
        <select id="m-editChange-<?= $c['id'] ?>-risk" name="risk" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <?php foreach (['Low', 'Medium', 'High'] as $r): ?><option value="<?= $r ?>" <?= $c['risk'] === $r ? 'selected' : '' ?>><?= esc(th_t('Changes.risk.' . $r, $r)) ?></option><?php endforeach ?>
        </select></div>
      <div><label for="m-editChange-<?= $c['id'] ?>-type" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.type') ?></label>
        <select id="m-editChange-<?= $c['id'] ?>-type" name="type" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <?php foreach (['Standard', 'Normal', 'Emergency'] as $ct): ?><option value="<?= $ct ?>" <?= $c['type'] === $ct ? 'selected' : '' ?>><?= esc(th_t('Changes.type.' . $ct, $ct)) ?></option><?php endforeach ?>
        </select></div>
      <div><label for="m-editChange-<?= $c['id'] ?>-window_at" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.window') ?></label>
        <input id="m-editChange-<?= $c['id'] ?>-window_at" name="window_at" type="datetime-local" value="<?= date('Y-m-d\TH:i', strtotime($c['window_at'])) ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] font-mono focus:border-brand"></div>
      <div><label for="m-editChange-<?= $c['id'] ?>-duration" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.duration') ?></label>
        <input id="m-editChange-<?= $c['id'] ?>-duration" name="duration" value="<?= esc($c['duration'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div class="sm:col-span-2"><label for="m-editChange-<?= $c['id'] ?>-impact" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.affected') ?></label>
        <input id="m-editChange-<?= $c['id'] ?>-impact" name="impact" value="<?= esc($c['impact'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div class="sm:col-span-2"><label for="m-editChange-<?= $c['id'] ?>-plan" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.plan') ?></label>
        <textarea id="m-editChange-<?= $c['id'] ?>-plan" name="plan" rows="3" class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] leading-relaxed focus:border-brand"><?= esc($c['plan']) ?></textarea></div>
      <div class="sm:col-span-2"><label for="m-editChange-<?= $c['id'] ?>-backout" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.backoutPlan') ?></label>
        <textarea id="m-editChange-<?= $c['id'] ?>-backout" name="backout" rows="2" class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] leading-relaxed focus:border-brand"><?= esc($c['backout']) ?></textarea></div>
    </div>
  </form>
</template>
<?php endforeach; endif ?>

<template id="tpl-newChange">
  <form method="post" action="<?= site_url('app/changes') ?>" data-modal-title="<?= esc(lang('Changes.new.title'), 'attr') ?>" data-modal-width="max-w-xl" data-submit="<?= esc(lang('Changes.new.submit'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <div class="sm:col-span-2"><label for="m-newChange-title" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.whatChanges') ?><span class="text-alert"> *</span></label>
        <input id="m-newChange-title" name="title" required class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div><label for="m-newChange-risk" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.risk') ?></label>
        <select id="m-newChange-risk" name="risk" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]"><?php foreach (['Low', 'Medium', 'High'] as $r): ?><option value="<?= $r ?>"><?= esc(th_t('Changes.risk.' . $r, $r)) ?></option><?php endforeach ?></select></div>
      <div><label for="m-newChange-type" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.type') ?></label>
        <select id="m-newChange-type" name="type" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]"><?php foreach (['Standard', 'Normal', 'Emergency'] as $ct): ?><option value="<?= $ct ?>"><?= esc(th_t('Changes.type.' . $ct, $ct)) ?></option><?php endforeach ?></select></div>
      <div><label for="m-newChange-impact" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.affected') ?></label>
        <input id="m-newChange-impact" name="impact" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div><label for="m-newChange-duration" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.expectedDuration') ?></label>
        <input id="m-newChange-duration" name="duration" placeholder="<?= esc(lang('Changes.field.durationPlaceholder'), 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div class="sm:col-span-2"><label for="m-newChange-plan" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.plan') ?><span class="text-alert"> *</span></label>
        <textarea id="m-newChange-plan" name="plan" rows="4" required class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] leading-relaxed focus:border-brand"></textarea></div>
      <div class="sm:col-span-2"><label for="m-newChange-backout" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Changes.field.backoutPlan') ?><span class="text-alert"> *</span></label>
        <textarea id="m-newChange-backout" name="backout" rows="3" required class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] leading-relaxed focus:border-brand"></textarea></div>
    </div>
  </form>
</template>
<?= $this->endSection() ?>
