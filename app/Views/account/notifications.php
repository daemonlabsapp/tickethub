<?= $this->extend($layout) ?>
<?= $this->section('content') ?>
<?php
helper('i18n');
$wrap = $layout === 'layouts/agent' ? 'p-5 max-w-[860px] mx-auto fade-in' : 'max-w-[860px] mx-auto py-6';
$inApp = \App\Libraries\NotificationPrefs::IN_APP;

// One row per event, one column per channel. An email trigger and an in-app
// kind that describe the same event share a row. Every checkbox keeps the
// field name it has always had (pref[<trigger>][email|in_app]), so saving is unchanged.
$paired = ['Public reply sent' => 'reply', 'Ticket assigned' => 'assigned', 'Ticket escalated' => 'escalated'];
$merged = []; // in-app kind => email trigger it is shown with
foreach ($paired as $mail => $kind) {
    if (isset($triggers[$mail], $triggers[$kind])) {
        $merged[$kind] = $mail;
    }
}
$notes = ['Ticket escalated' => lang('Account.notif.escalatedNote')];
$rows  = [];
foreach ($triggers as $trigger => $label) {
    if (isset($merged[$trigger])) {
        continue; // shown on its email trigger's row
    }
    if (isset($inApp[$trigger])) {
        $rows[] = ['label' => th_t('Account.notif.kind.' . $trigger, $label), 'email' => null, 'in_app' => $trigger, 'note' => ''];

        continue;
    }
    $kind = array_search($trigger, $merged, true) ?: null;
    $rows[] = [
        'label'  => $kind ? ($trigger === 'Ticket escalated' ? lang('Account.notif.escalatedAny') : th_t('Account.notif.kind.' . $kind, $inApp[$kind])) : th_t('Account.notif.template.' . $trigger, preg_replace('/\s*\(email\)$/', '', $label)),
        'email'  => $trigger,
        'in_app' => $kind,
        'note'   => $notes[$trigger] ?? '',
    ];
}
// A missing row means "on" (NotificationPrefs::wants defaults to true).
$pref = static fn (string $trigger, string $channel): bool => (bool) (int) (($prefs[$trigger] ?? [])[$channel] ?? 1);
$channels = ['email' => lang('Account.notif.email'), 'in_app' => lang('Account.notif.inApp')];
?>
<div class="<?= $wrap ?>">
  <div class="mb-5 flex items-start justify-between gap-4">
    <div>
      <h1 class="font-display text-[24px] font-semibold text-ink"><?= lang('Account.notif.title') ?></h1>
      <p class="text-[13px] text-muted mt-1"><?= lang('Account.notif.intro') ?></p>
    </div>
    <a href="<?= site_url('account/security') ?>" class="inline-flex items-center gap-1.5 h-9 px-3 rounded-lg border border-line bg-white text-[13px] font-medium text-ink-500 hover:bg-canvas"><?= th_icon('shield', 'w-4 h-4') ?> <?= lang('Account.security.title') ?></a>
  </div>

  <form method="post" action="<?= site_url('account/notifications') ?>">
    <?= csrf_field() ?>
    <section class="bg-white border border-line rounded-xl shadow-card overflow-hidden">
      <div class="flex items-center justify-between gap-3 px-4 h-12 border-b border-line">
        <h2 id="notif-events" class="font-display text-[14px] font-semibold text-ink"><?= lang('Account.notif.what') ?></h2>
        <span class="text-[12px] text-muted"><?= lang('Account.notif.unticked') ?></span>
      </div>
      <table class="w-full text-[13px]" aria-labelledby="notif-events">
        <thead>
          <tr class="bg-canvas border-b border-line text-[11px] uppercase tracking-[.09em] text-faint">
            <th scope="col" class="text-left font-semibold px-4 h-9"><?= lang('Account.notif.event') ?></th>
            <?php foreach ($channels as $chLabel): ?>
            <th scope="col" class="w-[72px] sm:w-[96px] text-center font-semibold px-1"><?= esc($chLabel) ?></th>
            <?php endforeach ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $r): ?>
          <tr class="border-b border-line last:border-0">
            <th scope="row" class="text-left font-normal px-4 py-2">
              <span class="block text-ink"><?= esc($r['label']) ?></span>
              <?php if ($r['note']): ?><span class="block text-[12px] text-faint"><?= esc($r['note']) ?></span><?php endif ?>
            </th>
            <?php foreach ($channels as $ch => $chLabel): $trigger = $r[$ch]; ?>
            <td class="text-center px-1 py-1">
              <?php if ($trigger !== null): ?>
              <label class="inline-grid place-items-center w-8 h-8 rounded-md hover:bg-canvas cursor-pointer">
                <input type="checkbox" name="pref[<?= esc($trigger, 'attr') ?>][<?= $ch ?>]" value="1" <?= $pref($trigger, $ch) ? 'checked' : '' ?>
                  aria-label="<?= esc(lang('Account.notif.cell', ['channel' => $chLabel, 'event' => $r['label']]), 'attr') ?>" class="w-4 h-4 rounded-sm border-line">
              </label>
              <?php else: ?>
              <span class="text-faint" aria-hidden="true">—</span><span class="sr-only"><?= esc(lang('Account.notif.notAvailable', [$chLabel])) ?></span>
              <?php endif ?>
            </td>
            <?php endforeach ?>
          </tr>
          <?php endforeach ?>
        </tbody>
      </table>
      <?php // A channel an event cannot use is not shown, but keeps the value it had stored before (nothing reads it). ?>
      <?php foreach ($triggers as $trigger => $label):
          foreach (array_keys($channels) as $ch):
              $shown = false;
              foreach ($rows as $r) {
                  $shown = $shown || $r[$ch] === $trigger;
              }
              if (! $shown && $pref($trigger, $ch)): ?>
      <input type="hidden" name="pref[<?= esc($trigger, 'attr') ?>][<?= $ch ?>]" value="1">
      <?php endif; endforeach; endforeach ?>
    </section>

    <section class="bg-white border border-line rounded-xl shadow-card mt-4">
      <div class="flex items-center justify-between gap-3 px-4 h-12 border-b border-line">
        <h2 class="font-display text-[14px] font-semibold text-ink"><?= lang('Account.notif.delivery') ?></h2>
      </div>
      <div class="p-4">
        <label class="flex items-start gap-2.5 rounded-lg border border-line bg-canvas p-3 cursor-pointer">
          <input type="checkbox" name="digest" value="1" <?= ! empty($digest) ? 'checked' : '' ?> class="w-4 h-4 rounded-sm border-line mt-0.5 shrink-0">
          <span class="text-[13px]"><span class="font-medium text-ink"><?= lang('Account.notif.digest') ?></span>
            <span class="block text-muted mt-0.5"><?= lang('Account.notif.digestBody') ?></span></span>
        </label>
      </div>
      <div class="flex items-center gap-2 px-4 py-3.5 border-t border-line bg-canvas rounded-b-xl">
        <span class="text-[12px] text-muted"><?= esc(lang('Account.notif.appliesTo', [$me['email']])) ?></span>
        <div class="flex-1"></div>
        <button type="submit" class="h-9 px-3.5 rounded-lg bg-brand hover:bg-brand-600 text-white text-[13px] font-semibold"><?= lang('Account.notif.save') ?></button>
      </div>
    </section>
  </form>
</div>
<?= $this->endSection() ?>
