<?= $this->extend('layouts/portal') ?>
<?= $this->section('content') ?>

<?php
helper('i18n');
$list = $tab === 'open' ? $open : $done;
$scope ??= 'mine';
$orgAvailable ??= false;
$isOrg = $scope === 'org';
// Every link keeps the other switch's state.
$link = static function (string $tabTo, string $scopeTo): string {
    $q = array_filter(['tab' => $tabTo === 'closed' ? 'closed' : null, 'scope' => $scopeTo === 'org' ? 'org' : null]);

    return site_url('portal/tickets') . ($q ? '?' . http_build_query($q) : '');
};
$pill = static fn (bool $on, string $h = 'h-8'): string => $h . ' px-3 rounded-lg text-[13px] font-medium inline-flex items-center ' . ($on ? 'bg-emphasis text-on-emphasis' : 'text-muted hover:bg-white hover:text-ink');
?>
<div class="max-w-[1120px] mx-auto px-5 py-8 fade-in">
  <h1 class="font-display text-[24px] font-semibold"><?= lang('Portal.mytickets.title') ?></h1>
  <p class="text-[13px] text-muted mt-1"><?= $isOrg ? lang('Portal.mytickets.introOrg') : lang('Portal.mytickets.intro') ?></p>
  <div class="flex flex-wrap items-center gap-3 mt-5 mb-3">
    <div class="flex gap-1">
      <a href="<?= $link('open', $scope) ?>"<?= $tab === 'open' ? ' aria-current="page"' : '' ?> class="<?= $pill($tab === 'open') ?>"><?= esc(lang('Portal.mytickets.open', [count($open)])) ?></a>
      <a href="<?= $link('closed', $scope) ?>"<?= $tab === 'closed' ? ' aria-current="page"' : '' ?> class="<?= $pill($tab === 'closed') ?>"><?= esc(lang('Portal.mytickets.resolved', [count($done)])) ?></a>
    </div>
    <?php if ($orgAvailable): ?>
    <nav class="ml-auto flex gap-1 p-0.5 rounded-lg border border-line bg-white" aria-label="<?= esc(lang('Portal.mytickets.scopeLabel'), 'attr') ?>">
      <a href="<?= $link($tab, 'mine') ?>"<?= ! $isOrg ? ' aria-current="true"' : '' ?> class="<?= $pill(! $isOrg, 'h-7') ?>"><?= lang('Portal.mytickets.scopeMine') ?></a>
      <a href="<?= $link($tab, 'org') ?>"<?= $isOrg ? ' aria-current="true"' : '' ?> class="<?= $pill($isOrg, 'h-7') ?>"><?= lang('Portal.mytickets.scopeOrg') ?></a>
    </nav>
    <?php endif ?>
  </div>
  <div class="bg-white border border-line rounded-xl overflow-hidden">
    <?php if ($list): ?>
      <?php foreach ($list as $t): ?>
        <?= view('portal/_ticket_row', ['t' => $t, 'users' => $users, 'showRequester' => $isOrg, 'meId' => (int) $me['id']]) ?>
      <?php endforeach ?>
    <?php else: ?>
      <?= th_empty('inbox', lang('Portal.mytickets.emptyTitle'), lang('Portal.mytickets.emptyBody'),
          '<a href="' . site_url('portal/new') . '" class="inline-flex items-center gap-1.5 h-9 px-3.5 rounded-lg bg-brand hover:bg-brand-600 text-white text-[13px] font-semibold">' . th_icon('plus', 'w-4 h-4') . esc(lang('Common.btn.newRequest')) . '</a>') ?>
    <?php endif ?>
  </div>
</div>
<?= $this->endSection() ?>
