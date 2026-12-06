<?= $this->extend('layouts/portal') ?>
<?= $this->section('content') ?>

<?php
helper('i18n');
$s = th_sla($t);
$open = th_is_open($t);
$agent = $t['agent_id'] ? ($users[(int) $t['agent_id']] ?? null) : null;
// Resolved tickets stay repliable within the admin's reopen window — that
// reopens them, as promised below. PortalController::reply enforces the same rule.
// A colleague seeing this through organization sharing may reply while it is
// open, but rating and reopening stay with the person who raised it.
$asColleague ??= false;
$reopenWindow = ! $open && ! $asColleague && \App\Libraries\TicketIntake::requesterCanReopen($t);
$canReply = $open || $reopenWindow;
$raisedBy = $users[(int) $t['requester_id']] ?? null;
?>
<div class="max-w-[820px] mx-auto px-5 py-8 fade-in">
  <a href="<?= site_url('portal/tickets' . ($asColleague ? '?scope=org' : '')) ?>" class="inline-flex items-center gap-1 text-[13px] text-muted hover:text-ink mb-4"><?= th_icon('back', 'w-3.5 h-3.5') ?> <?= lang('Portal.mytickets.title') ?></a>
  <?php if ($asColleague): ?>
  <p class="mb-3 rounded-lg border border-line bg-canvas px-3 py-2 text-[13px] text-ink-500 flex items-start gap-1.5"><?= th_icon('user', 'w-3.5 h-3.5 mt-0.5 shrink-0') ?>
    <?= esc(lang('Portal.ticket.colleagueNote', ['name' => $raisedBy['name'] ?? lang('Portal.ticket.unknown')])) ?></p>
  <?php endif ?>
  <div class="bg-white border border-line rounded-xl shadow-card p-5">
    <div class="flex flex-wrap items-center gap-2 mb-2">
      <?php // Same markup as th_status_chip(), with the label translated (the colour stays keyed on the stored status). ?>
      <span class="font-mono text-[12px] text-faint"><?= esc($t['code']) ?></span><span class="inline-flex items-center h-[22px] px-2 rounded-md border text-[11px] font-semibold tracking-wide <?= TH_STATUS[$t['status']] ?? TH_STATUS['Closed'] ?>"><?= esc(th_t('Common.status.' . $t['status'], $t['status'])) ?></span>
      <span class="text-[12px] text-muted"><?= esc(th_t('Common.type.' . $t['type'], $t['type'])) ?> · <?= esc($t['category']) ?></span>
    </div>
    <h1 class="font-display text-[24px] font-semibold leading-snug"><?= esc($t['subject']) ?></h1>
    <div class="grid sm:grid-cols-3 gap-3 mt-4 pt-4 border-t border-line">
      <div><div class="text-[11px] uppercase tracking-[.09em] text-faint"><?= lang('Portal.ticket.opened') ?></div>
        <div class="text-[13px] text-ink-500 mt-0.5"><?= th_date($t['created_at']) ?></div></div>
      <div><div class="text-[11px] uppercase tracking-[.09em] text-faint"><?= lang('Portal.ticket.handledBy') ?></div>
        <div class="text-[13px] text-ink-500 mt-0.5 flex items-center gap-1.5"><?= $agent ? th_avatar($agent, 20) . esc($agent['name']) : lang('Portal.ticket.beingAssigned') ?></div></div>
      <?php // Past the target: no alarm-red date for the requester, just who is on it. ?>
      <?php $late = $open && $s['remaining'] < 0; ?>
      <div><div class="text-[11px] uppercase tracking-[.09em] text-faint"><?= $open ? ($late ? lang('Portal.ticket.resolution') : lang('Portal.ticket.aimResolveBy')) : lang('Portal.ticket.resolved') ?></div>
        <?php if ($late): ?>
        <div class="text-[13px] mt-0.5 text-muted"><?= esc($agent ? lang('Portal.ticket.lateAgent', ['name' => explode(' ', $agent['name'])[0]]) : lang('Portal.ticket.lateTeam')) ?></div>
        <?php else: ?>
        <div class="text-[13px] mt-0.5 text-ink-500"><?= $open ? th_date($t['res_due']) : th_date($t['resolved_at'] ?? $t['updated_at']) ?></div>
        <?php endif ?></div>
    </div>
    <?php if (! empty($ccList)): // Read-only: only the service desk changes who is copied. ?>
    <div class="mt-4 pt-4 border-t border-line">
      <div class="text-[11px] uppercase tracking-[.09em] text-faint"><?= lang('Portal.ticket.copied') ?></div>
      <div class="text-[13px] text-ink-500 mt-0.5 break-words"><?= esc(implode(', ', $ccList)) ?></div>
      <div class="text-[12px] text-faint mt-0.5"><?= lang('Portal.ticket.copiedHint') ?></div>
    </div>
    <?php endif ?>
    <?php if (! empty($fieldValues)): ?>
    <div class="grid sm:grid-cols-3 gap-3 mt-4 pt-4 border-t border-line">
      <?php foreach ($fieldValues as $fv): ?>
      <div><div class="text-[11px] uppercase tracking-[.09em] text-faint"><?= esc($fv['label']) ?></div>
        <div class="text-[13px] text-ink-500 mt-0.5 break-words"><?= esc($fv['value']) ?></div></div>
      <?php endforeach ?>
    </div>
    <?php endif ?>
  </div>

  <?php if (! $asColleague): ?>
  <?php if (! $open && $t['csat_score'] === null): ?>
  <div class="mt-4 bg-white border border-brand-100 rounded-xl p-5">
    <h2 class="font-display text-[16px] font-semibold"><?= lang('Portal.csat.title') ?></h2>
    <p class="text-[13px] text-muted mt-1"><?= lang('Portal.csat.oneTap') ?></p>
    <div class="flex gap-1.5 mt-3">
      <?php for ($n = 1; $n <= 5; $n++): ?>
      <form method="post" action="<?= site_url('portal/tickets/' . $t['code'] . '/rate') ?>"><?= csrf_field() ?>
        <input type="hidden" name="score" value="<?= $n ?>">
        <button type="submit" class="w-10 h-10 rounded-lg border border-line grid place-items-center text-line hover:text-signal-400 hover:border-signal-100 transition" aria-label="<?= esc(lang('Portal.csat.outOf5', [$n]), 'attr') ?>">
          <?= th_icon('star', 'w-5 h-5 fill-current') ?></button>
      </form>
      <?php endfor ?>
    </div>
  </div>
  <?php endif ?>
  <?php if ($t['csat_score'] !== null): ?>
  <div class="mt-4 bg-brand-50 border border-brand-100 rounded-xl p-4 flex items-center gap-3">
    <div class="flex gap-0.5 text-signal-400">
      <?php for ($i = 0; $i < 5; $i++): ?><?= th_icon('star', 'w-4 h-4 ' . ($i < (int) $t['csat_score'] ? 'fill-current' : 'text-brand-100 fill-current')) ?><?php endfor ?>
    </div>
    <span class="text-[13px] text-ink-500"><?= esc(lang('Portal.csat.ratedThanks', [(int) $t['csat_score']])) ?></span>
  </div>
  <?php // A low score without a reason tells the service desk nothing actionable. ?>
  <?php if ((int) $t['csat_score'] <= 3 && ! $t['csat_comment']): ?>
  <div class="mt-3 bg-white border border-line rounded-xl p-5">
    <h2 id="csat-why" class="font-display text-[16px] font-semibold"><?= lang('Portal.csat.whatWrong') ?></h2>
    <p class="text-[13px] text-muted mt-1"><?= lang('Portal.csat.whyBody') ?></p>
    <form method="post" action="<?= site_url('portal/tickets/' . $t['code'] . '/rate') ?>" class="mt-3 flex flex-wrap gap-2">
      <?= csrf_field() ?>
      <input name="comment" required maxlength="2000" aria-labelledby="csat-why" placeholder="<?= esc(lang('Portal.csat.placeholderLow'), 'attr') ?>"
             class="flex-1 min-w-[220px] h-9 px-2.5 rounded-lg border border-line text-[13px] placeholder:text-faint focus:border-brand">
      <button type="submit" class="h-9 px-3.5 rounded-lg bg-brand hover:bg-brand-600 text-white text-[13px] font-semibold"><?= lang('Portal.csat.send') ?></button>
    </form>
  </div>
  <?php elseif ($t['csat_comment']): ?>
  <div class="mt-3 bg-canvas border border-line rounded-xl p-4">
    <div class="text-[11px] uppercase tracking-[.09em] text-faint mb-1"><?= lang('Portal.csat.yourFeedback') ?></div>
    <p class="text-[13px] text-ink-500 leading-relaxed"><?= esc($t['csat_comment']) ?></p>
  </div>
  <?php endif ?>
  <?php endif ?>
  <?php endif // ! $asColleague ?>

  <div class="mt-4 space-y-3">
    <?php foreach ($messages as $m):
      $by = $users[(int) $m['user_id']] ?? null;
      $isAgent = $by && in_array($by['role'], ['Administrator', 'Supervisor', 'Agent'], true);
      if ($m['kind'] === 'system'): ?>
      <div class="flex items-center gap-3 py-1.5"><span class="h-px flex-1 bg-line"></span>
        <span class="text-[12px] text-faint"><?= esc($m['body']) ?> · <?= th_rel($m['created_at']) ?></span><span class="h-px flex-1 bg-line"></span></div>
    <?php else: ?>
      <div class="flex gap-3">
        <div class="pt-0.5"><?= th_avatar($by, 32) ?></div>
        <div class="min-w-0 flex-1 rounded-xl border p-3.5 bg-white border-line">
          <div class="flex items-center gap-2 mb-1.5">
            <span class="text-[13px] font-semibold text-ink"><?= esc($by['name'] ?? lang('Portal.ticket.unknown')) ?></span>
            <span class="text-[11px] text-faint"><?= $isAgent ? esc($by['title'] ?? lang('Common.role.Agent')) : lang('Common.role.Requester') ?></span>
            <?php if ($m['kind'] === 'description'): ?><span class="text-[11px] font-bold uppercase tracking-wide text-faint"><?= lang('Portal.ticket.originalRequest') ?></span><?php endif ?>
            <span class="ml-auto text-[12px] text-faint" title="<?= th_date($m['created_at']) ?>"><?= th_rel($m['created_at']) ?></span>
          </div>
          <div class="text-[14px] leading-relaxed text-ink-500"><?= th_message_html($m) ?></div>
          <?= th_att_chips($m['attachments']) ?>
        </div>
      </div>
    <?php endif; endforeach ?>
  </div>

  <?php if ($canReply): ?>
  <div class="mt-4 bg-white border <?= $reopenWindow ? 'border-signal-100' : 'border-line' ?> rounded-xl shadow-card p-4">
    <?php if ($reopenWindow): ?>
    <p class="text-[13px] text-signal-text mb-2 flex items-start gap-1.5"><?= th_icon('warn', 'w-3.5 h-3.5 mt-0.5 shrink-0') ?>
      <?= esc(lang('Portal.ticket.reopenWarn', [th_dur(5 * 86400 - (time() - strtotime($t['resolved_at'])))])) ?></p>
    <?php endif ?>
    <form method="post" action="<?= site_url('portal/tickets/' . $t['code'] . '/reply') ?>" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <label for="reply-body" class="block text-[13px] font-medium text-ink-500 mb-2"><?= $reopenWindow ? lang('Portal.ticket.reopenLabel') : lang('Portal.ticket.addLabel') ?></label>
      <?php // The editor's inline "Markdown · paste or drop images" hint is replaced by the Formatting tips disclosure below. ?>
      <div class="rounded-lg border border-line px-3 pt-2 pb-1 focus-within:border-brand">
        <textarea id="reply-body" name="body" rows="4" placeholder="<?= esc(lang('Portal.ticket.replyPlaceholder'), 'attr') ?>"
          data-editor data-toolbar="light"
          data-preview-url="<?= site_url('portal/preview') ?>"
          data-upload-url="<?= site_url('portal/tickets/' . $t['code'] . '/inline-image') ?>"
          class="w-full text-[14px] leading-relaxed resize-y border-0 focus:ring-0 outline-hidden placeholder:text-faint bg-transparent"></textarea>
      </div>
      <div class="flex items-center gap-2 mt-2">
        <label class="inline-flex items-center gap-1.5 h-9 px-3 rounded-lg border border-line text-[13px] text-muted hover:bg-canvas cursor-pointer focus-within:border-brand focus-within:text-ink">
          <?= th_icon('clip', 'w-3.5 h-3.5') ?><?= lang('Portal.ticket.attach') ?><input type="file" name="files[]" multiple class="sr-only" data-file-count><span class="font-mono text-[12px]" aria-live="polite"></span></label>
        <div class="flex-1"></div>
        <button type="submit" class="inline-flex items-center gap-1.5 h-9 px-3.5 rounded-lg bg-brand hover:bg-brand-600 text-white text-[13px] font-semibold"><?= th_icon('send', 'w-3.5 h-3.5') ?><?= lang('Portal.csat.send') ?></button>
      </div>
      <details class="mt-2 group">
        <summary class="inline-flex items-center gap-1 text-[12px] text-muted hover:text-ink cursor-pointer list-none [&::-webkit-details-marker]:hidden">
          <?= th_icon('right', 'w-3 h-3 transition group-open:rotate-90') ?><?= lang('Portal.ticket.formattingTips') ?></summary>
        <?php $tipCode = static fn (string $key): string => '<code class="font-mono">' . esc(lang('Portal.ticket.' . $key)) . '</code>'; ?>
        <div class="mt-2 rounded-lg border border-line bg-canvas p-3 text-[12px] text-ink-500 leading-relaxed">
          <ul class="grid sm:grid-cols-2 gap-x-6 gap-y-1">
            <li><?= lang('Portal.ticket.tipBold', [$tipCode('sampleBold'), $tipCode('sampleItalic')]) ?></li>
            <li><?= lang('Portal.ticket.tipList', [$tipCode('sampleItem')]) ?></li>
            <li><?= lang('Portal.ticket.tipCode', [$tipCode('sampleCode')]) ?></li>
            <li><?= lang('Portal.ticket.tipLink', [$tipCode('sampleLink')]) ?></li>
          </ul>
          <p class="mt-2 text-muted"><?= lang('Portal.ticket.tipScreenshots') ?></p>
        </div>
      </details>
    </form>
  </div>
  <?php else: ?>
  <div class="mt-4 rounded-xl border border-line bg-white p-4 text-[13px] text-muted">
    <?= esc($asColleague
        ? lang('Portal.ticket.colleagueClosedNote', ['status' => mb_strtolower(th_t('Common.status.' . $t['status'], $t['status'])), 'name' => $raisedBy['name'] ?? lang('Portal.ticket.unknown')])
        : lang('Portal.ticket.closedNote', ['status' => mb_strtolower(th_t('Common.status.' . $t['status'], $t['status']))])) ?>
    <a href="<?= site_url('portal/new') ?>" class="text-brand font-medium hover:underline ml-1"><?= lang('Portal.ticket.raiseNew') ?></a>
  </div>
  <?php endif ?>
</div>
<?= th_markdown_css() ?>
<?= $this->endSection() ?>

<?= $this->section('modals') ?>
<script src="<?= base_url('assets/js/editor.js') ?>" defer></script>
<?= $this->endSection() ?>
