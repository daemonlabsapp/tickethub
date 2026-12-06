<?php
/**
 * CSAT from the resolution email. Standalone (no session user, so not the
 * portal layout). Vars: state (invalid|open|pick|thanks|rated|commented),
 * t (ticket|null), token, canComment.
 */
helper('i18n');
$score = $t['csat_score'] ?? null;
$canComment = $canComment ?? false;
$stars = static function (int $n, string $active = 'text-signal-400') {
    $html = '<div class="flex gap-0.5 ' . $active . '">';
    for ($i = 0; $i < 5; $i++) {
        $html .= th_icon('star', 'w-5 h-5 fill-current ' . ($i < $n ? '' : 'text-line'));
    }

    return $html . '</div>';
};
?>
<!DOCTYPE html>
<html lang="<?= esc(th_locale(), 'attr') ?>" class="h-full">
<head>
<?php $brandName = \App\Libraries\Branding::name(); ?>
<?= view('partials/head', ['title' => lang('Portal.rate.title') . ' · ' . str_replace('TicketHub', $brandName, lang('Nav.portal.titleSuffix'))]) ?>
</head>
<body class="h-full">
<div class="min-h-full bg-canvas flex flex-col">
  <header class="bg-white border-b border-line">
    <div class="max-w-[640px] mx-auto px-5 h-16 flex items-center gap-2.5">
      <?= \App\Libraries\Branding::mark(28) ?>
      <span class="font-display font-semibold text-[14px]"><?= esc($brandName) ?> <span class="text-muted font-normal"><?= lang('Nav.portal.help') ?></span></span>
    </div>
  </header>
  <main class="flex-1">
    <div class="max-w-[640px] mx-auto px-5 py-10 fade-in">
      <?php if ($state === 'invalid'): ?>
      <div class="bg-white border border-line rounded-xl shadow-card p-6">
        <h1 class="font-display text-[20px] font-semibold"><?= lang('Portal.rate.expiredTitle') ?></h1>
        <p class="text-[14px] text-muted mt-2 leading-relaxed"><?= lang('Portal.rate.expiredBody') ?></p>
        <a href="<?= site_url('portal/tickets') ?>" class="inline-flex items-center mt-4 h-9 px-3.5 rounded-lg bg-brand hover:bg-brand-600 text-white text-[13px] font-semibold"><?= lang('Portal.mytickets.title') ?></a>
      </div>

      <?php elseif ($state === 'open'): ?>
      <div class="bg-white border border-line rounded-xl shadow-card p-6">
        <div class="font-mono text-[12px] text-faint"><?= esc($t['code']) ?></div>
        <h1 class="font-display text-[20px] font-semibold mt-1"><?= esc($t['subject']) ?></h1>
        <p class="text-[14px] text-muted mt-2 leading-relaxed"><?= lang('Portal.rate.reopenedBody') ?></p>
        <a href="<?= site_url('portal/tickets/' . $t['code']) ?>" class="inline-flex items-center mt-4 h-9 px-3.5 rounded-lg border border-line bg-white text-[13px] font-medium text-ink-500 hover:bg-canvas"><?= lang('Portal.rate.openTicket') ?></a>
      </div>

      <?php elseif ($state === 'pick'): ?>
      <div class="bg-white border border-line rounded-xl shadow-card p-6">
        <div class="font-mono text-[12px] text-faint"><?= esc($t['code']) ?></div>
        <h1 class="font-display text-[20px] font-semibold mt-1"><?= lang('Portal.csat.title') ?></h1>
        <p class="text-[14px] text-muted mt-1"><?= esc($t['subject']) ?></p>
        <?php $pre = (int) ($preselect ?? 0); ?>
        <form method="post" action="<?= site_url('portal/rate/' . $token . '/submit') ?>" class="flex gap-1.5 sm:gap-2 mt-5">
          <?= csrf_field() ?>
          <?php foreach ([1 => lang('Portal.rate.score1'), 2 => lang('Portal.rate.score2'), 3 => lang('Portal.rate.score3'), 4 => lang('Portal.rate.score4'), 5 => lang('Portal.rate.score5')] as $n => $label): ?>
          <button type="submit" name="score" value="<?= $n ?>" class="flex-1 min-w-0 flex flex-col items-center gap-1.5 py-3 px-0.5 rounded-xl border transition <?= $pre === $n ? 'border-signal-100 bg-signal-50 text-signal-400' : 'border-line text-line hover:border-signal-100 hover:bg-signal-50 hover:text-signal-400' ?>" aria-label="<?= esc(lang('Portal.csat.outOf5', [$n]), 'attr') ?>">
            <?= th_icon('star', 'w-6 h-6 fill-current') ?><span class="text-[11px] sm:text-[12px] text-muted"><?= $label ?></span></button>
          <?php endforeach ?>
        </form>
        <p class="text-[12px] text-faint mt-4"><?= $pre ? lang('Portal.rate.confirmHint') : lang('Portal.rate.oneTapHint') ?> <?= lang('Portal.rate.noSignIn') ?></p>
      </div>

      <?php else: // thanks | rated | commented ?>
      <div class="bg-white border border-brand-100 rounded-xl shadow-card p-6">
        <div class="font-mono text-[12px] text-faint"><?= esc($t['code']) ?></div>
        <h1 class="font-display text-[20px] font-semibold mt-1"><?= $state === 'thanks' ? lang('Portal.csat.thanks') : ($state === 'commented' ? lang('Portal.csat.commentThanks') : lang('Portal.rate.alreadyRated')) ?></h1>
        <div class="flex items-center gap-3 mt-3">
          <?= $stars((int) $score) ?>
          <span class="text-[13px] text-ink-500"><?= esc(lang('Portal.rate.scoreFor', ['score' => (int) $score, 'subject' => $t['subject']])) ?></span>
        </div>

        <?php if ($canComment): ?>
        <form method="post" action="<?= site_url('portal/rate/' . $token) ?>" class="mt-5 pt-5 border-t border-line">
          <?= csrf_field() ?>
          <label for="rate-comment" class="block text-[13px] font-medium text-ink-500 mb-1.5"><?= (int) $score <= 3 ? lang('Portal.csat.whatWrong') : lang('Portal.csat.addAnything') ?> <span class="text-faint font-normal">(<?= lang('Common.label.optional') ?>)</span></label>
          <textarea id="rate-comment" name="comment" rows="3" maxlength="2000" placeholder="<?= esc(lang((int) $score <= 3 ? 'Portal.csat.placeholderLow' : 'Portal.csat.placeholderHigh'), 'attr') ?>"
            class="w-full px-3 py-2.5 rounded-lg border border-line text-[14px] leading-relaxed placeholder:text-faint focus:border-brand"></textarea>
          <div class="flex items-center gap-2 mt-2">
            <span class="text-[12px] text-faint"><?= lang('Portal.rate.onceWithin') ?></span>
            <div class="flex-1"></div>
            <button type="submit" class="h-9 px-3.5 rounded-lg bg-brand hover:bg-brand-600 text-white text-[13px] font-semibold"><?= lang('Portal.csat.send') ?></button>
          </div>
        </form>
        <?php elseif (! empty($t['csat_comment'])): ?>
        <div class="mt-4 bg-canvas border border-line rounded-xl p-4">
          <div class="text-[11px] uppercase tracking-[.09em] text-faint mb-1"><?= lang('Portal.csat.yourFeedback') ?></div>
          <p class="text-[13px] text-ink-500 leading-relaxed"><?= esc($t['csat_comment']) ?></p>
        </div>
        <?php endif ?>
        <a href="<?= site_url('portal/tickets/' . $t['code']) ?>" class="inline-flex items-center mt-5 text-[13px] text-brand font-medium hover:underline"><?= lang('Portal.rate.openInPortal') ?></a>
      </div>
      <?php endif ?>
    </div>
  </main>
  <footer class="border-t border-line">
    <div class="max-w-[640px] mx-auto px-5 py-5 text-[13px] text-muted"><?= lang('Nav.footer.ext') ?> · <?= lang('Nav.footer.hours') ?></div>
  </footer>
</div>
</body>
</html>
