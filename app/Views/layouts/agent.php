<?php helper('i18n'); $brandName = \App\Libraries\Branding::name(); ?>
<!DOCTYPE html>
<html lang="<?= esc(th_locale(), 'attr') ?>" class="h-full">
<head>
<?= view('partials/head', ['title' => ($title ?? $brandName) . ' · ' . $brandName]) ?>
</head>
<body class="h-full">
<?= th_skip_link() ?>
<div class="h-full flex">

  <?php
    $navItems = [
        ['dashboard', lang('Nav.agent.dashboard'), 'grid', null],
        ['tickets', lang('Nav.agent.tickets'), 'inbox', $navOpenCount ?? null],
        ['problems', lang('Nav.agent.problems'), 'warn', null],
        ['changes', lang('Nav.agent.changes'), 'branch', ($navApprovals ?? 0) ?: null],
        ['assets', lang('Nav.agent.assets'), 'server', null],
        ['catalog', lang('Nav.agent.catalog'), 'layers', null],
        ['kb', lang('Nav.agent.kb'), 'book', null],
        ['reports', lang('Nav.agent.reports'), 'chart', null],
    ];
    if (($me['role'] ?? '') === \App\Enums\Role::Administrator->value) {
        $navItems[] = ['admin', lang('Nav.agent.admin'), 'cog', null];
    }
    $cur = $nav ?? 'dashboard';
  ?>
  <?php /* Below lg the sidebar is an off-canvas drawer: invisible (so not focusable or read) until
           the menu button opens it; app.js toggles -translate-x-full and max-lg:invisible together. */ ?>
  <aside id="sidebar" class="sidebar fixed lg:static z-40 inset-y-0 left-0 w-[218px] bg-ink flex flex-col shrink-0 -translate-x-full max-lg:invisible lg:translate-x-0 transition-[transform,visibility]">
    <div class="h-14 flex items-center gap-2.5 px-4 border-b border-white/[.07]">
      <?= \App\Libraries\Branding::mark(28) ?>
      <div class="leading-none min-w-0">
        <div class="font-display font-semibold text-[13px] text-white truncate"><?= esc($brandName) ?></div>
        <?php if (($brandSub = \App\Libraries\Branding::subtitle()) !== ''): ?><div class="text-[11px] tracking-[.14em] text-inverse-faint uppercase mt-[3px] truncate"><?= esc($brandSub) ?></div><?php endif ?>
      </div>
      <button type="button" data-action="closeNav" class="lg:hidden ml-auto text-inverse-faint hover:text-white" aria-label="<?= esc(lang('Nav.closeMenu'), 'attr') ?>"><?= th_icon('x') ?></button>
    </div>
    <nav aria-label="<?= esc(lang('Nav.mainMenu'), 'attr') ?>" class="flex-1 overflow-y-auto p-2.5 space-y-0.5 relative">
      <?php foreach ($navItems as [$view, $label, $ic, $count]): $on = $cur === $view; ?>
      <a href="<?= site_url('app/' . $view) ?>"<?= $on ? ' aria-current="page"' : '' ?> class="group relative w-full flex items-center gap-2.5 h-9 px-2.5 rounded-lg text-[13px] font-medium transition
        <?= $on ? 'bg-white/9 text-white' : 'text-inverse-muted hover:text-white hover:bg-white/5' ?>">
        <span class="<?= $on ? 'text-brand-100' : 'text-inverse-faint group-hover:text-inverse-muted' ?>" aria-hidden="true"><?= th_icon($ic, 'w-[17px] h-[17px]') ?></span>
        <span class="flex-1 text-left"><?= esc($label) ?></span>
        <?php if ($count): ?><span class="font-mono text-[11px] <?= $on ? 'text-white' : 'text-inverse-faint' ?>"><?= $count ?></span><?php endif ?>
        <?php if ($on): ?><i class="absolute -left-2.5 top-1/2 -translate-y-1/2 w-[3px] h-5 rounded-r bg-brand-100" aria-hidden="true"></i><?php endif ?>
      </a>
      <?php endforeach ?>
    </nav>
    <div class="p-2.5 border-t border-white/[.07]">
      <button type="button" data-popover="userMenu" data-popover-place="above-start" data-popover-width="300" aria-haspopup="menu" aria-expanded="false" class="w-full flex items-center gap-2.5 p-1.5 rounded-lg hover:bg-white/5 text-left">
        <?= th_avatar($me, 30) ?>
        <span class="min-w-0 flex-1">
          <span class="block text-[13px] font-medium text-white truncate"><?= esc($me['name']) ?></span>
          <span class="block text-[11px] text-inverse-faint truncate"><?= esc(th_t('Common.role.' . $me['role'], $me['role'])) ?></span>
        </span>
        <span class="text-inverse-faint"><?= th_icon('down', 'w-3.5 h-3.5') ?></span>
      </button>
      <div class="px-1.5 pt-2 pb-0.5 font-mono text-[11px] text-inverse-faint"><?= esc(\App\Libraries\Branding::versionLabel()) ?></div>
    </div>
  </aside>

  <div id="navScrim" class="hidden fixed inset-0 bg-ink/40 z-30 lg:hidden"></div>

  <div class="flex-1 flex flex-col min-w-0">
    <header class="h-14 bg-white border-b border-line flex items-center gap-3 px-4 shrink-0">
      <button type="button" data-action="openNav" aria-controls="sidebar" aria-expanded="false" class="lg:hidden text-muted" aria-label="<?= esc(lang('Nav.openMenu'), 'attr') ?>"><?= th_icon('grid', 'w-5 h-5') ?></button>
      <button type="button" data-modal="palette" aria-haspopup="dialog" aria-keyshortcuts="Control+K Meta+K" class="group flex items-center gap-2 h-9 w-full min-w-0 max-w-[340px] px-3 rounded-lg border border-line bg-canvas hover:bg-white hover:border-[#CBD1DC] transition text-left">
        <span class="text-faint"><?= th_icon('search', 'w-4 h-4') ?></span>
        <span class="text-[13px] text-faint flex-1 min-w-0 truncate"><?= lang('Nav.searchPlaceholder') ?></span>
        <kbd class="hidden sm:inline font-mono text-[11px] text-faint border border-line bg-white rounded-sm px-1.5 py-0.5">Ctrl K</kbd>
      </button>
      <div class="flex-1"></div>
      <?php
        // Past due = the queue's "Past due" view and the dashboard KPI. Tickets
        // waiting on the requester have their SLA clock paused, so they are shown
        // as a separate figure rather than silently left out.
        $runningLate = (int) ($overdueCount ?? 0);
        $pausedLate  = (int) ($pausedPastDue ?? 0);
        $allLate     = $runningLate + $pausedLate;
      ?>
      <?php if ($allLate > 0):
        $lateTitle = lang('Nav.late.title', [$allLate])
            . ($pausedLate > 0 ? ' ' . lang('Nav.late.paused', [$pausedLate]) : '')
            . ' ' . lang('Nav.late.opens');
      ?>
      <a href="<?= site_url('app/tickets?view=overdue') ?>" title="<?= esc($lateTitle, 'attr') ?>" class="hidden md:inline-flex shrink-0 whitespace-nowrap items-center gap-1.5 h-8 px-2.5 rounded-lg bg-alert-50 border border-alert-100 text-alert text-[12px] font-semibold hover:border-alert">
        <?= th_icon('warn', 'w-3.5 h-3.5') ?> <?= esc(lang('Nav.pastDue', [$runningLate])) ?><?php if ($pausedLate > 0): ?><span class="font-medium"> · <?= esc(lang('Nav.late.pausedShort', [$pausedLate])) ?></span><?php endif ?></a>
      <?php endif ?>
      <?= th_btn('<span class="hidden sm:inline">' . lang('Common.btn.newTicket') . '</span>', 'type="button" data-modal="newTicket" aria-haspopup="dialog" aria-label="' . esc(lang('Common.btn.newTicket'), 'attr') . '"', 'brand', 'plus', 'md') ?>
      <?= th_theme_toggle('hidden sm:grid') ?>
      <button type="button" data-fetch-popover="<?= site_url('app/notifications') ?>" data-popover-place="below-end" data-popover-width="380" data-popover-role="dialog" data-popover-label="<?= esc(lang('Nav.notifications'), 'attr') ?>" aria-haspopup="dialog" aria-expanded="false" class="relative shrink-0 w-9 h-9 grid place-items-center rounded-lg text-muted hover:bg-canvas" aria-label="<?= esc(! empty($unreadCount) ? lang('Nav.notificationsUnread', [(int) $unreadCount]) : (! empty($notifAttention) ? lang('Nav.notificationsNew') : lang('Nav.notifications')), 'attr') ?>">
        <?= th_icon('bell', 'w-[18px] h-[18px]') ?>
        <?php if (! empty($unreadCount)): ?>
          <span class="absolute -top-0.5 -right-0.5 min-w-[18px] h-[18px] px-1 rounded-full bg-alert text-white text-[11px] font-bold leading-[18px] text-center font-mono" aria-hidden="true"><?= (int) $unreadCount > 99 ? '99+' : (int) $unreadCount ?></span>
        <?php elseif (! empty($notifAttention)): ?><i class="absolute top-2 right-2 w-1.5 h-1.5 rounded-full bg-alert" aria-hidden="true"></i><?php endif ?></button>
      <button type="button" data-popover="userMenu" data-popover-place="below-end" data-popover-width="300" aria-haspopup="menu" aria-expanded="false" aria-label="<?= esc(lang('Nav.accountMenu'), 'attr') ?>" class="lg:hidden shrink-0 rounded-full"><?= th_avatar($me, 30) ?></button>
    </header>
    <main id="view" tabindex="-1" class="flex-1 overflow-y-auto focus:outline-none">
      <?php
      // Administrators only: a one-line warning when the address or HTTPS setup is
      // wrong. Cheap checks plus the certificate result cached by the Address tab —
      // never a network call on an ordinary page.
      if (($me['role'] ?? '') === \App\Enums\Role::Administrator->value && ($tab ?? '') !== 'address') {
          $addrProblems = array_values(array_filter(
              \App\Libraries\SiteAddress::check(\App\Libraries\SiteAddress::gather(service('request')), \App\Libraries\SiteAddress::cachedCertificate()),
              static fn ($i) => $i['level'] !== 'info'
          ));
          if ($addrProblems !== []) {
              $isError = in_array('error', array_column($addrProblems, 'level'), true);
              echo '<a href="' . site_url('app/admin/address') . '" class="flex items-center gap-2.5 px-5 py-2 border-b text-[13px] '
                  . ($isError ? 'bg-alert-50 border-alert-100 text-alert' : 'bg-signal-50 border-signal-100 text-signal-text') . ' hover:underline">'
                  . th_icon('warn', 'w-4 h-4 shrink-0') . '<span class="font-semibold">' . esc($addrProblems[0]['title']) . '</span>'
                  . (count($addrProblems) > 1 ? '<span>' . esc(lang('Nav.address.more', [count($addrProblems) - 1])) . '</span>' : '')
                  . '<span class="ml-auto shrink-0 font-medium">' . esc(lang('Nav.address.link')) . '</span></a>';
          }
      }
      ?>
      <?= $this->renderSection('content') ?>
    </main>
  </div>
</div>

<div id="modalRoot"></div>
<?= view('partials/toasts', ['bottom' => 'bottom-5']) ?>

<!-- ============ shared modal templates ============ -->
<?= $this->include('agent/_new_ticket_modal') ?>

<?php
  // Account menu: an anchored dropdown (data-popover="userMenu"), not a modal.
  // Links and actions are role="menuitem" (arrow keys move between them);
  // the appearance and language controls sit below as ordinary buttons/links.
  $menuItem = 'w-full flex items-center gap-2.5 h-9 px-2.5 rounded-lg text-[13px] font-medium text-ink-500 hover:bg-canvas hover:text-ink focus-visible:bg-canvas text-left';
?>
<template id="tpl-userMenu">
  <div class="p-1.5">
    <div class="flex items-center gap-2.5 px-2.5 pt-1.5 pb-2.5" title="<?= esc(lang('Nav.menu.signedInAs', ['name' => $me['name'], 'role' => th_t('Common.role.' . $me['role'], $me['role'])]), 'attr') ?>">
      <?= th_avatar($me, 36) ?>
      <div class="min-w-0">
        <div class="text-[14px] font-semibold text-ink truncate"><?= esc($me['name']) ?></div>
        <div class="text-[12px] text-muted truncate"><?= esc($me['email']) ?></div>
      </div>
    </div>
    <div role="menu" aria-label="<?= esc(lang('Nav.menu.workspace'), 'attr') ?>" class="border-t border-line pt-1.5">
      <a role="menuitem" href="<?= site_url('app/dashboard') ?>" aria-current="true" class="w-full flex items-start gap-2.5 px-2.5 py-2 rounded-lg bg-brand-50 text-left">
        <span class="text-brand mt-0.5" aria-hidden="true"><?= th_icon('grid', 'w-4 h-4') ?></span>
        <span class="min-w-0"><span class="block text-[13px] font-semibold text-ink"><?= lang('Nav.menu.agentWorkspace') ?></span>
        <span class="block text-[12px] text-muted"><?= lang('Nav.menu.agentWorkspaceSub') ?></span></span></a>
      <a role="menuitem" href="<?= site_url('portal') ?>" class="w-full flex items-start gap-2.5 px-2.5 py-2 rounded-lg hover:bg-canvas focus-visible:bg-canvas text-left">
        <span class="text-faint mt-0.5" aria-hidden="true"><?= th_icon('user', 'w-4 h-4') ?></span>
        <span class="min-w-0"><span class="block text-[13px] font-semibold text-ink"><?= lang('Nav.menu.employeePortal') ?></span>
        <span class="block text-[12px] text-muted"><?= lang('Nav.menu.employeePortalSub') ?></span></span></a>
      <div class="my-1.5 border-t border-line" role="separator"></div>
      <a role="menuitem" href="<?= site_url('account/security') ?>" class="<?= $menuItem ?>"><span class="text-faint" aria-hidden="true"><?= th_icon('shield', 'w-4 h-4') ?></span><?= lang('Nav.menu.security') ?></a>
      <a role="menuitem" href="<?= site_url('account/notifications') ?>" class="<?= $menuItem ?>"><span class="text-faint" aria-hidden="true"><?= th_icon('bell', 'w-4 h-4') ?></span><?= lang('Nav.menu.notificationPrefs') ?></a>
      <button role="menuitem" type="button" data-modal="changePassword" class="<?= $menuItem ?>"><span class="text-faint" aria-hidden="true"><?= th_icon('lock', 'w-4 h-4') ?></span><?= lang('Nav.password.change') ?></button>
    </div>
    <div class="border-t border-line mt-1.5 px-2.5 py-2.5 grid gap-2.5">
      <div>
        <div class="text-[11px] font-semibold uppercase tracking-[.09em] text-faint mb-1.5"><?= lang('Nav.menu.appearance') ?></div>
        <?= th_theme_picker() ?>
      </div>
      <div>
        <div class="text-[11px] font-semibold uppercase tracking-[.09em] text-faint mb-1.5"><?= lang('Nav.menu.language') ?></div>
        <?= $this->include('partials/lang_picker') ?>
      </div>
    </div>
    <div role="menu" aria-label="<?= esc(lang('Common.btn.signOut'), 'attr') ?>" class="border-t border-line pt-1.5">
      <form method="post" action="<?= site_url('logout') ?>" class="m-0" role="none"><?= csrf_field() ?>
        <button role="menuitem" type="submit" class="<?= $menuItem ?>"><span class="text-faint" aria-hidden="true"><?= th_icon('logout', 'w-4 h-4') ?></span><?= lang('Common.btn.signOut') ?></button>
      </form>
    </div>
    <div class="px-2.5 pt-1 pb-0.5 font-mono text-[11px] text-faint"><?= esc(\App\Libraries\Branding::versionLabel()) ?></div>
  </div>
</template>

<template id="tpl-changePassword">
  <form method="post" action="<?= site_url('account/password') ?>" data-modal-title="<?= esc(lang('Nav.password.change'), 'attr') ?>" data-modal-sub="<?= esc(lang('Nav.password.changeSub'), 'attr') ?>" data-submit="<?= esc(lang('Nav.password.change'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid gap-3.5">
      <div><label for="pw-current" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Nav.password.current') ?></label>
        <input id="pw-current" name="current" type="password" required autocomplete="current-password" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div><label for="pw-new" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Nav.password.new') ?></label>
        <input id="pw-new" name="password" type="password" required minlength="8" autocomplete="new-password" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div><label for="pw-repeat" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Nav.password.repeat') ?></label>
        <input id="pw-repeat" name="confirm" type="password" required minlength="8" autocomplete="new-password" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
    </div>
  </form>
</template>

<template id="tpl-palette">
  <?php /* Pinned near the top (data-modal-pin) so the dialog does not jump as results change.
           ARIA combobox: the input owns the listbox and points at the active option. */ ?>
  <div data-modal-title="<?= esc(lang('Nav.palette.title'), 'attr') ?>" data-modal-sub="<?= esc(lang('Nav.palette.sub'), 'attr') ?>" data-modal-width="max-w-xl" data-modal-pin>
    <input id="paletteInput" type="text" role="combobox" aria-expanded="true" aria-controls="paletteResults" aria-autocomplete="list" aria-haspopup="listbox"
      data-palette-url="<?= site_url('app/search') ?>" placeholder="<?= esc(lang('Nav.palette.placeholder'), 'attr') ?>" autocomplete="off" spellcheck="false"
      class="w-full h-10 px-3 rounded-lg border border-line text-[14px] mb-3 focus:border-brand">
    <div class="h-[340px] max-h-[50vh] overflow-y-auto -mx-1" data-palette-scroll>
      <div id="paletteResults" role="listbox" aria-label="<?= esc(lang('Nav.palette.results'), 'attr') ?>"></div>
      <p data-palette-empty class="hidden px-3 py-6 text-center text-[13px] text-muted"></p>
    </div>
    <div class="flex items-center gap-3 pt-2.5 mt-1 border-t border-line text-[11px] text-faint" aria-hidden="true">
      <span><kbd class="font-mono">↑</kbd> <kbd class="font-mono">↓</kbd> <?= esc(lang('Nav.palette.move')) ?></span>
      <span><kbd class="font-mono">Enter</kbd> <?= esc(lang('Nav.palette.open')) ?></span>
      <span><kbd class="font-mono">Esc</kbd> <?= esc(lang('Nav.palette.close')) ?></span>
    </div>
    <p data-palette-status class="sr-only" aria-live="polite"></p>
  </div>
</template>

<?= $this->renderSection('modals') ?>

<?php $toast = session()->getFlashdata('toast'); ?>
<script<?= \App\Libraries\Csp::attr() ?>>
window.TH = {
  csrfName: <?= th_js(csrf_token()) ?>,
  csrfValue: <?= th_js(csrf_hash()) ?>,
  appBase: <?= th_js(site_url('app')) ?>,
  locale: <?= th_js(th_locale()) ?>,
  i18n: <?= th_js(th_js_i18n()) ?>,
  toast: <?= $toast ? th_js($toast) : 'null' ?>
};
</script>
<script src="<?= base_url('assets/js/theme.js') ?>"></script>
<script src="<?= base_url('assets/js/app.js') ?>"></script>
</body>
</html>
