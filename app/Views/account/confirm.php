<?= $this->extend($layout) ?>
<?= $this->section('content') ?>
<?php
$inputCls = 'w-full h-9 px-2.5 rounded-lg border border-line bg-white text-[13px] placeholder:text-faint focus:border-brand';
$wrap     = $layout === 'layouts/agent' ? 'p-5 max-w-[480px] mx-auto fade-in' : 'max-w-[480px] mx-auto py-6';
?>
<div class="<?= $wrap ?>">
  <h1 class="font-display text-[24px] font-semibold text-ink mb-1"><?= esc(lang('Account.confirm.title')) ?></h1>
  <p class="text-[13px] text-muted mb-4"><?= esc(lang('Account.confirm.intro')) ?></p>
  <?php if ($method === 'none'): ?>
  <div class="rounded-xl border border-line bg-white p-4 text-[13px] text-ink-500">
    <?= esc(lang('Account.confirm.signInAgain')) ?>
    <div class="mt-3"><a href="<?= site_url('logout') ?>" class="inline-flex items-center h-9 px-3.5 rounded-lg bg-brand hover:bg-brand-600 text-white text-[13px] font-semibold"><?= esc(lang('Account.confirm.signOut')) ?></a></div>
  </div>
  <?php else: ?>
  <form method="post" action="<?= site_url('account/confirm') ?>" class="rounded-xl border border-line bg-white p-4 space-y-3">
    <?= csrf_field() ?>
    <div>
      <label for="confirm-secret" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= esc(lang($method === 'password' ? 'Account.security.yourPassword' : 'Account.security.currentCode')) ?></label>
      <?php if ($method === 'password'): ?>
      <input id="confirm-secret" name="password" type="password" required autofocus autocomplete="current-password" class="<?= $inputCls ?>">
      <?php else: ?>
      <input id="confirm-secret" name="code" required autofocus inputmode="numeric" autocomplete="one-time-code" placeholder="123456" class="<?= $inputCls ?> font-mono">
      <?php endif ?>
    </div>
    <button type="submit" class="h-9 px-3.5 rounded-lg bg-brand hover:bg-brand-600 text-white text-[13px] font-semibold"><?= esc(lang('Account.confirm.continue')) ?></button>
  </form>
  <?php endif ?>
</div>
<?= $this->endSection() ?>
