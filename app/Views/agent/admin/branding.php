<?php
/**
 * Admin → Branding tab body.
 * Vars: $brand (stored setting values), $brandColor (?#RRGGBB), $brandPalette, $brandLogo (?url), $brandFavicon (?url), $inputCls.
 */
use App\Libraries\Branding;

helper('i18n'); // th_ui() translates the button-text colour name
$lbl    = 'block text-[12px] font-medium text-ink-500 mb-1.5';
$hint   = 'text-[12px] text-faint mt-1';
$check  = 'w-[15px] h-[15px] rounded-sm border-line';
$fileCls = 'w-full text-[13px] text-muted file:mr-3 file:h-8 file:px-3 file:rounded-lg file:border file:border-line file:bg-white file:text-[13px] file:font-medium file:text-ink-500 file:cursor-pointer';
$footer = 'flex items-center gap-2 px-4 py-3.5 border-t border-line bg-canvas rounded-b-xl';
$v      = static fn (string $k): string => esc($brand[$k] ?? '', 'attr');
$rgb    = static fn (array $c): string => 'rgb(' . $c[0] . ',' . $c[1] . ',' . $c[2] . ')';
$pl     = $brandPalette['light'];
$pd     = $brandPalette['dark'];
$ratio  = static fn (float $r): string => number_format($r, 1) . ':1';
?>
<div class="space-y-4">
<form method="post" action="<?= site_url('app/admin/branding') ?>" enctype="multipart/form-data" class="space-y-4">
  <?= csrf_field() ?>

  <!-- ============ Name and wording ============ -->
  <section class="bg-white border border-line rounded-xl shadow-card">
    <?= th_card_head(esc(lang('Admin.branding.wording.title')), '<span class="text-muted">' . lang('Admin.branding.wording.sub') . '</span>') ?>
    <div class="p-4 grid sm:grid-cols-2 gap-3.5">
      <div>
        <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.branding.wording.name') ?></span>
          <input name="brand_name" value="<?= $v('brand_name') ?>" maxlength="<?= Branding::MAX_NAME ?>" placeholder="<?= Branding::DEFAULT_NAME ?>" class="<?= $inputCls ?>"></label>
        <p class="<?= $hint ?>"><?= esc(lang('Admin.branding.wording.nameHint', [Branding::DEFAULT_NAME, TICKETHUB_VERSION])) ?></p>
      </div>
      <div>
        <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.branding.wording.subtitle') ?></span>
          <input name="brand_subtitle" value="<?= $v('brand_subtitle') ?>" maxlength="<?= Branding::MAX_SUBTITLE ?>" placeholder="<?= esc(lang('Common.tagline'), 'attr') ?>" class="<?= $inputCls ?>"></label>
        <label class="mt-2 inline-flex items-center gap-2 text-[13px] text-ink-500"><input type="checkbox" name="brand_subtitle_hide" value="1" <?= ($brand['brand_subtitle_hide'] ?? '') === '1' ? 'checked' : '' ?> class="<?= $check ?>"> <?= lang('Admin.branding.wording.hideSubtitle') ?></label>
        <p class="<?= $hint ?>"><?= lang('Admin.branding.wording.subtitleHint') ?></p>
      </div>
      <div class="sm:col-span-2">
        <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.branding.wording.headline') ?></span>
          <input name="brand_headline" value="<?= $v('brand_headline') ?>" maxlength="<?= Branding::MAX_HEADLINE ?>" placeholder="<?= esc(lang('Auth.login.pitch'), 'attr') ?>" class="<?= $inputCls ?>"></label>
      </div>
      <div class="sm:col-span-2">
        <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.branding.wording.tagline') ?></span>
          <textarea name="brand_tagline" rows="2" maxlength="<?= Branding::MAX_TAGLINE ?>" placeholder="<?= esc(lang('Auth.login.pitchBody'), 'attr') ?>" class="w-full px-2.5 py-2 rounded-lg border border-line bg-white text-[13px] placeholder:text-faint focus:border-brand"><?= esc($brand['brand_tagline'] ?? '') ?></textarea></label>
        <p class="<?= $hint ?>"><?= lang('Admin.branding.wording.taglineHint') ?></p>
      </div>
    </div>
  </section>

  <!-- ============ Logo and favicon ============ -->
  <section class="bg-white border border-line rounded-xl shadow-card">
    <?= th_card_head(esc(lang('Admin.branding.images.title')), '<span class="text-muted">' . lang('Admin.branding.images.sub') . '</span>') ?>
    <div class="p-4 grid sm:grid-cols-2 gap-5">
      <div>
        <div class="<?= $lbl ?>"><?= lang('Admin.branding.images.logo') ?></div>
        <div class="flex items-center gap-2 mb-3">
          <?php if ($brandLogo): ?>
          <span class="h-11 px-3 rounded-lg border border-line bg-white grid place-items-center"><img src="<?= esc($brandLogo, 'attr') ?>" alt="<?= esc(lang('Admin.branding.images.logoLight'), 'attr') ?>" class="h-8 max-w-[140px] object-contain"></span>
          <span class="th-inverse h-11 px-3 rounded-lg bg-ink grid place-items-center"><img src="<?= esc($brandLogo, 'attr') ?>" alt="<?= esc(lang('Admin.branding.images.logoDark'), 'attr') ?>" class="h-8 max-w-[140px] object-contain"></span>
          <?php else: ?>
          <span class="h-11 px-3 rounded-lg border border-line bg-canvas inline-flex items-center gap-2 text-[13px] text-muted"><?= Branding::mark(32) ?> <?= lang('Admin.branding.images.defaultMark') ?></span>
          <?php endif ?>
        </div>
        <label class="block"><span class="sr-only"><?= lang('Admin.branding.images.uploadLogo') ?></span>
          <input type="file" name="logo" accept="image/png,image/jpeg,image/webp" class="<?= $fileCls ?>"></label>
        <?php if ($brandLogo): ?>
        <label class="mt-2 inline-flex items-center gap-2 text-[13px] text-ink-500"><input type="checkbox" name="remove_logo" value="1" class="<?= $check ?>"> <?= lang('Admin.branding.images.removeLogo') ?></label>
        <?php endif ?>
        <p class="<?= $hint ?>"><?= lang('Admin.branding.images.logoHint') ?></p>
      </div>
      <div>
        <div class="<?= $lbl ?>"><?= lang('Admin.branding.images.favicon') ?></div>
        <div class="flex items-center gap-2 mb-3">
          <?php if ($brandFavicon): ?>
          <span class="w-11 h-11 rounded-lg border border-line bg-white grid place-items-center"><img src="<?= esc($brandFavicon, 'attr') ?>" alt="<?= esc(lang('Admin.branding.images.currentFavicon'), 'attr') ?>" class="w-8 h-8 object-contain"></span>
          <?php else: ?>
          <span class="h-11 px-3 rounded-lg border border-line bg-canvas inline-flex items-center text-[13px] text-muted"><?= $brandLogo ? lang('Admin.branding.images.usingLogo') : lang('Admin.branding.images.defaultFavicon') ?></span>
          <?php endif ?>
        </div>
        <label class="block"><span class="sr-only"><?= lang('Admin.branding.images.uploadFavicon') ?></span>
          <input type="file" name="favicon" accept="image/png,image/jpeg,image/webp" class="<?= $fileCls ?>"></label>
        <?php if ($brandFavicon): ?>
        <label class="mt-2 inline-flex items-center gap-2 text-[13px] text-ink-500"><input type="checkbox" name="remove_favicon" value="1" class="<?= $check ?>"> <?= $brandLogo ? lang('Admin.branding.images.removeFaviconUseLogo') : lang('Admin.branding.images.removeFavicon') ?></label>
        <?php endif ?>
        <p class="<?= $hint ?>"><?= lang('Admin.branding.images.faviconHint') ?></p>
      </div>
    </div>
  </section>

  <!-- ============ Brand colour ============ -->
  <section class="bg-white border border-line rounded-xl shadow-card">
    <?= th_card_head(esc(lang('Admin.branding.colour.title')), '<span class="' . ($brandColor ? 'text-brand' : 'text-faint') . ' font-semibold">' . ($brandColor ? esc($brandColor) : lang('Admin.branding.colour.default')) . '</span>') ?>
    <div class="p-4 grid sm:grid-cols-2 gap-3.5">
      <div>
        <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.branding.colour.hex') ?></span>
          <input name="brand_color" value="<?= $v('brand_color') ?>" maxlength="7" pattern="#?([0-9a-fA-F]{3}|[0-9a-fA-F]{6})" placeholder="<?= Branding::DEFAULT_COLOR ?>" spellcheck="false" autocomplete="off" class="<?= $inputCls ?> font-mono"></label>
        <p class="<?= $hint ?>"><?= lang('Admin.branding.colour.hint') ?></p>
      </div>
      <div class="rounded-lg border border-line bg-canvas p-3">
        <div class="text-[11px] font-semibold uppercase tracking-[.09em] text-faint mb-2"><?= lang('Admin.branding.colour.palette') ?></div>
        <div class="flex flex-wrap items-center gap-2">
          <?php foreach ([[lang('Admin.branding.colour.brand'), $pl['brand']], [lang('Admin.branding.colour.hover'), $pl['brand600']], [lang('Admin.branding.colour.tint'), $pl['brand100']], [lang('Admin.branding.colour.wash'), $pl['brand50']], [lang('Admin.branding.colour.dark'), $pd['brand']]] as [$name, $c]): ?>
          <span class="inline-flex items-center gap-1.5 text-[12px] text-muted"><i class="w-5 h-5 rounded-md border border-line" style="background:<?= $rgb($c) ?>"></i><?= $name ?></span>
          <?php endforeach ?>
        </div>
        <div class="mt-3 flex flex-wrap items-center gap-3">
          <span class="inline-flex items-center h-8 px-3 rounded-lg text-[13px] font-semibold" style="background:<?= $rgb($pl['brand']) ?>;color:<?= $rgb($pl['onBrand']) ?>"><?= lang('Admin.branding.colour.sampleButton') ?></span>
          <span class="text-[13px] font-medium" style="color:<?= $rgb($pl['brand']) ?>"><?= lang('Admin.branding.colour.sampleLink') ?></span>
        </div>
        <div class="mt-2 text-[12px] text-muted">
          <?= esc(lang('Admin.branding.colour.ratios', [$ratio($brandPalette['ratios']['page']), th_ui('Admin.branding.colour.text.' . $brandPalette['onBrandText'], $brandPalette['onBrandText']), $ratio($brandPalette['ratios']['onBrand']), $ratio($brandPalette['ratios']['darkPage'])])) ?>
        </div>
      </div>
    </div>
    <div class="<?= $footer ?>">
      <span class="text-[12px] text-muted"><?= lang('Admin.branding.applies') ?></span>
      <div class="flex-1"></div>
      <?= th_btn(esc(lang('Admin.branding.save')), 'type="submit"', 'brand', '', 'md') ?>
    </div>
  </section>
</form>

<form method="post" action="<?= site_url('app/admin/branding/reset') ?>" data-confirm="<?= esc(lang('Admin.branding.resetConfirm'), 'attr') ?>" data-confirm-label="<?= esc(lang('Admin.branding.reset'), 'attr') ?>" class="flex justify-end">
  <?= csrf_field() ?>
  <?= th_btn(esc(lang('Admin.branding.reset')), 'type="submit"', 'danger', 'refresh') ?>
</form>
</div>
