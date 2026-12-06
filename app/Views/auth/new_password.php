<?php helper('i18n'); ?>
<!DOCTYPE html>
<html lang="<?= esc(service('request')->getLocale(), 'attr') ?>" class="h-full">
<head>
<?= view('partials/head', ['title' => lang('Auth.newPassword.title') . ' · ' . \App\Libraries\Branding::name()]) ?>
</head>
<body class="h-full">
<?= th_skip_link() ?>
<main id="view" tabindex="-1" class="min-h-full grid place-items-center p-6 bg-canvas focus:outline-none">
  <div class="w-full max-w-[400px]">
    <div class="flex items-center gap-2.5 mb-8">
      <?= \App\Libraries\Branding::mark(32) ?>
      <span class="font-display font-semibold text-[16px]"><?= esc(\App\Libraries\Branding::name()) ?></span>
    </div>
    <h1 class="font-display text-[24px] font-semibold"><?= lang('Auth.newPassword.heading') ?></h1>
    <p class="text-[13px] text-muted mt-1"><?= lang('Auth.newPassword.intro') ?></p>

    <?php $toast = session()->getFlashdata('toast'); ?>
    <?php if ($toast && ($toast['kind'] ?? '') === 'warn'): ?>
    <div class="mt-4 flex items-start gap-2.5 rounded-lg border border-alert-100 bg-alert-50 p-3 text-[13px] text-alert">
      <?= th_icon('warn', 'w-4 h-4 mt-0.5 shrink-0') ?><?= esc($toast['msg']) ?>
    </div>
    <?php endif ?>

    <form method="post" action="<?= site_url('account/password') ?>" class="mt-5 space-y-4">
      <?= csrf_field() ?>
      <div>
        <label for="np-current" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Auth.newPassword.current') ?></label>
        <input id="np-current" name="current" autocomplete="current-password" type="password" required autofocus
          class="w-full h-10 px-3 rounded-lg border border-line bg-white text-[14px] focus:border-brand">
      </div>
      <div>
        <label for="np-password" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Auth.newPassword.password') ?></label>
        <input id="np-password" name="password" autocomplete="new-password" type="password" required minlength="12"
          class="w-full h-10 px-3 rounded-lg border border-line bg-white text-[14px] focus:border-brand">
      </div>
      <div>
        <label for="np-confirm" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Auth.newPassword.repeat') ?></label>
        <input id="np-confirm" name="confirm" autocomplete="new-password" type="password" required minlength="12"
          class="w-full h-10 px-3 rounded-lg border border-line bg-white text-[14px] focus:border-brand">
      </div>
      <button type="submit" class="w-full h-10 rounded-lg bg-brand hover:bg-brand-600 text-white text-[14px] font-semibold transition"><?= lang('Auth.newPassword.submit') ?></button>
    </form>
    <a href="<?= site_url('logout') ?>" class="inline-block text-[13px] text-muted hover:text-ink mt-5"><?= lang('Auth.newPassword.signOut') ?></a>
  </div>
</main>
</body>
</html>
