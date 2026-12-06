<?php
/*
 * Language preference in the account menu (layouts/agent.php, layouts/portal.php):
 * Automatic / English / Français. Each is a ?lang= link; App\Filters\Locale stores
 * the choice in the session and in users.locale ("auto" clears both, so the
 * browser's language and then the site default apply again).
 * Vars: me (the signed-in user row, optional).
 */
helper('i18n');
$supported = config('App')->supportedLocales;
$current   = session()->get('locale');
if (! is_string($current) || ! in_array($current, $supported, true)) {
    $current = (string) ($me['locale'] ?? '');
}
if (! in_array($current, $supported, true)) {
    $current = 'auto';
}
$choices = ['auto' => [lang('Account.language.auto'), lang('Account.language.autoTitle')]];
foreach ($supported as $loc) {
    $choices[$loc] = [lang('Common.lang.' . $loc), lang('Common.lang.' . $loc)];
}
?>
<div class="inline-flex items-center gap-1 flex-wrap" role="group" aria-label="<?= esc(lang('Common.label.language'), 'attr') ?>">
  <?php foreach ($choices as $code => [$label, $title]): $on = $code === $current; ?>
  <a href="<?= esc(th_lang_url($code), 'attr') ?>"<?= $code !== 'auto' ? ' hreflang="' . esc($code, 'attr') . '" lang="' . esc($code, 'attr') . '"' : '' ?><?= $on ? ' aria-current="true"' : '' ?> title="<?= esc($title, 'attr') ?>"
    class="h-8 px-3 rounded-lg border text-[13px] font-medium inline-flex items-center transition <?= $on ? 'border-brand bg-brand-50 text-brand' : 'border-line text-ink-500 hover:bg-canvas' ?>"><?= esc($label) ?></a>
  <?php endforeach ?>
</div>
