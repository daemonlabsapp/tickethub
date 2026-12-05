<?php helper('i18n'); ?>
<!DOCTYPE html>
<html lang="<?= esc(th_locale(), 'attr') ?>" class="h-full">
<head>
<?= view('partials/head', ['title' => ($title ?? lang('Portal.home.title')) . ' · ' . lang('Nav.portal.titleSuffix')]) ?>
</head>
<body class="h-full">
<?php // Below md the section links move to a fixed bottom tab bar; the padding keeps the footer clear of it. ?>
<div class="min-h-full flex flex-col bg-canvas pb-[calc(60px+env(safe-area-inset-bottom))] md:pb-0">
  <?php
    $openCount = $portalOpenCount ?? 0;
    // [path, label, pnav key, icon]. Pages outside these sections (new request, account) pass
    // another pnav, so no tab is highlighted for them.
    $links = [
        ['portal', lang('Nav.portal.home'), 'home', 'home'],
        ['portal/catalog', lang('Nav.portal.catalog'), 'catalog', 'layers'],
        ['portal/kb', lang('Nav.portal.kb'), 'kb', 'book'],
        ['portal/tickets', lang('Nav.portal.mytickets'), 'mytickets', 'inbox'],
    ];
    $cur = $pnav ?? '';
  ?>
  <header class="bg-white border-b border-line sticky top-0 z-30">
    <div class="max-w-[1120px] mx-auto px-5 h-16 flex items-center gap-3 md:gap-6">
      <a href="<?= site_url('portal') ?>" class="flex items-center gap-2.5 shrink-0" aria-label="<?= esc(lang('Common.app') . ' ' . lang('Nav.portal.help'), 'attr') ?>">
        <span class="w-7 h-7 rounded-md bg-brand grid place-items-center font-display font-bold text-[13px] text-white" aria-hidden="true">TH</span>
        <span class="font-display font-semibold text-[14px] hidden sm:block"><?= lang('Common.app') ?> <span class="text-muted font-normal"><?= lang('Nav.portal.help') ?></span></span>
      </a>
      <nav class="hidden md:flex items-center gap-1 flex-1 min-w-0">
        <?php foreach ($links as [$path, $label, $key]): ?>
        <a href="<?= site_url($path) ?>"<?= $cur === $key ? ' aria-current="page"' : '' ?> class="h-8 px-2.5 rounded-lg text-[13px] font-medium whitespace-nowrap transition inline-flex items-center
          <?= $cur === $key ? 'bg-canvas text-ink' : 'text-muted hover:text-ink' ?>"><?= esc($label) ?><?php if ($key === 'mytickets' && $openCount): ?><span class="ml-1 font-mono text-[11px] text-brand"><?= $openCount ?></span><?php endif ?></a>
        <?php endforeach ?>
      </nav>
      <span class="flex-1 md:hidden"></span>
      <a href="<?= site_url('portal/new') ?>" aria-label="<?= esc(lang('Common.btn.newRequest'), 'attr') ?>" class="inline-flex items-center justify-center gap-1.5 h-9 min-w-9 px-2.5 sm:px-3 rounded-lg bg-brand hover:bg-brand-600 text-white text-[13px] font-semibold shrink-0">
        <?= th_icon('plus', 'w-4 h-4') ?><span class="hidden sm:inline"><?= lang('Common.btn.newRequest') ?></span></a>
      <?= th_theme_toggle('hidden sm:grid') ?>
      <button type="button" data-popover="userMenu" data-popover-place="below-end" data-popover-width="300" aria-label="<?= esc(lang('Nav.menu.account'), 'attr') ?>" aria-haspopup="menu" aria-expanded="false" class="shrink-0 rounded-full"><?= th_avatar($me, 32) ?></button>
    </div>
  </header>

  <main id="view" class="flex-1">
    <?= $this->renderSection('content') ?>
  </main>

  <nav class="md:hidden fixed bottom-0 inset-x-0 z-30 bg-white border-t border-line pb-[env(safe-area-inset-bottom)]">
    <div class="grid grid-cols-4 h-[60px]">
      <?php foreach ($links as [$path, $label, $key, $ic]): $on = $cur === $key; ?>
      <a href="<?= site_url($path) ?>"<?= $on ? ' aria-current="page"' : '' ?> class="flex flex-col items-center justify-center gap-1 px-1 min-w-0 transition <?= $on ? 'text-brand' : 'text-muted hover:text-ink' ?>">
        <span class="relative"><?= th_icon($ic, 'w-5 h-5') ?><?php if ($key === 'mytickets' && $openCount): ?><span class="absolute -top-1.5 -right-3 min-w-4 h-4 px-1 rounded-full bg-brand text-white font-mono text-[11px] leading-4 text-center"><?= $openCount ?></span><?php endif ?></span>
        <span class="max-w-full truncate text-[11px] font-medium leading-tight"><?= esc($label) ?></span>
      </a>
      <?php endforeach ?>
    </div>
  </nav>

  <footer class="border-t border-line mt-10">
    <div class="max-w-[1120px] mx-auto px-5 py-6 flex flex-wrap items-center gap-x-6 gap-y-2 text-[13px] text-muted">
      <span><?= lang('Nav.footer.ext') ?></span><span><?= lang('Nav.footer.hours') ?></span>
      <span><?= lang('Nav.footer.urgent') ?></span>
      <span class="ml-auto flex items-center gap-3">
        <?= th_lang_switcher() ?>
        <span class="font-mono text-[11px] text-faint"><?= esc(lang('Common.version', [TICKETHUB_VERSION])) ?></span>
      </span>
    </div>
  </footer>
</div>

<div id="modalRoot"></div>
<div id="toastRoot" class="fixed bottom-20 md:bottom-5 left-1/2 -translate-x-1/2 z-90 flex flex-col items-center gap-2"></div>

<?php
  // Account menu: an anchored dropdown (data-popover), like the agent workspace's.
  $menuItem = 'w-full flex items-center gap-2.5 h-9 px-2.5 rounded-lg text-[13px] font-medium text-ink-500 hover:bg-canvas hover:text-ink focus-visible:bg-canvas text-left';
?>
<template id="tpl-userMenu">
  <div class="p-1.5">
    <div class="flex items-center gap-2.5 px-2.5 pt-1.5 pb-2.5">
      <?= th_avatar($me, 36) ?>
      <div class="min-w-0">
        <div class="text-[14px] font-semibold text-ink truncate"><?= esc($me['name']) ?></div>
        <div class="text-[12px] text-muted truncate"><?= esc($me['email']) ?></div>
      </div>
    </div>
    <div role="menu" aria-label="<?= esc(lang('Nav.menu.account'), 'attr') ?>" class="border-t border-line pt-1.5">
      <?php if (in_array($me['role'], ['Administrator', 'Supervisor', 'Agent'], true)): ?>
      <a role="menuitem" href="<?= site_url('app/dashboard') ?>" class="<?= $menuItem ?>"><span class="text-faint" aria-hidden="true"><?= th_icon('grid', 'w-4 h-4') ?></span><?= lang('Nav.menu.backToWorkspace') ?></a>
      <div class="my-1.5 border-t border-line" role="separator"></div>
      <?php endif ?>
      <a role="menuitem" href="<?= site_url('account/security') ?>" class="<?= $menuItem ?>"><span class="text-faint" aria-hidden="true"><?= th_icon('shield', 'w-4 h-4') ?></span><?= lang('Nav.menu.security') ?></a>
      <a role="menuitem" href="<?= site_url('account/notifications') ?>" class="<?= $menuItem ?>"><span class="text-faint" aria-hidden="true"><?= th_icon('bell', 'w-4 h-4') ?></span><?= lang('Nav.menu.notificationPrefs') ?></a>
      <button role="menuitem" type="button" data-modal="changePassword" class="<?= $menuItem ?>"><span class="text-faint" aria-hidden="true"><?= th_icon('lock', 'w-4 h-4') ?></span><?= lang('Nav.password.change') ?></button>
    </div>
    <div class="border-t border-line mt-1.5 px-2.5 py-2.5 grid gap-2.5">
      <div>
        <div class="text-[11px] font-semibold uppercase tracking-[.09em] text-faint mb-1.5"><?= lang('Nav.menu.appearance') ?></div>
        <?= th_theme_picker() ?>
      </div>
      <div class="flex items-center justify-between gap-2">
        <div class="text-[11px] font-semibold uppercase tracking-[.09em] text-faint"><?= lang('Nav.menu.language') ?></div>
        <?= th_lang_switcher() ?>
      </div>
    </div>
    <div role="menu" aria-label="<?= esc(lang('Common.btn.signOut'), 'attr') ?>" class="border-t border-line pt-1.5">
      <form method="post" action="<?= site_url('logout') ?>" class="m-0" role="none"><?= csrf_field() ?>
        <button role="menuitem" type="submit" class="<?= $menuItem ?>"><span class="text-faint" aria-hidden="true"><?= th_icon('logout', 'w-4 h-4') ?></span><?= lang('Common.btn.signOut') ?></button>
      </form>
    </div>
  </div>
</template>

<template id="tpl-changePassword">
  <form method="post" action="<?= site_url('account/password') ?>" data-modal-title="<?= esc(lang('Nav.password.change'), 'attr') ?>" data-submit="<?= esc(lang('Nav.password.change'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid gap-3.5">
      <div><label for="pw-current" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Nav.password.current') ?></label>
        <input id="pw-current" name="current" type="password" required autocomplete="current-password" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div><label for="pw-new" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Nav.password.new') ?></label>
        <input id="pw-new" name="password" type="password" required minlength="12" autocomplete="new-password" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div><label for="pw-confirm" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Nav.password.repeat') ?></label>
        <input id="pw-confirm" name="confirm" type="password" required minlength="12" autocomplete="new-password" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
    </div>
  </form>
</template>

<?= $this->renderSection('modals') ?>

<?php $toast = session()->getFlashdata('toast'); ?>
<script<?= \App\Libraries\Csp::attr() ?>>
window.TH = {
  csrfName: '<?= csrf_token() ?>',
  csrfValue: '<?= csrf_hash() ?>',
  locale: <?= th_js(th_locale()) ?>,
  i18n: { theme: <?= th_js(['system' => lang('Common.theme.system'), 'light' => lang('Common.theme.light'), 'dark' => lang('Common.theme.dark'), 'toggle' => lang('Common.theme.toggle', ['{0}'])]) ?> },
  toast: <?= $toast ? th_js($toast) : 'null' ?>
};
</script>
<script src="<?= base_url('assets/js/theme.js') ?>"></script>
<script src="<?= base_url('assets/js/app.js') ?>"></script>
</body>
</html>
