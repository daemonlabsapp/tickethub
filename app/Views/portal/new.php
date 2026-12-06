<?= $this->extend('layouts/portal') ?>
<?= $this->section('content') ?>

<?php
helper('i18n');
$myAssets = $myAssets ?? [];
// A Lookup field with no options of its own and an asset/device label is the
// requester's device: offer their own assigned assets instead of free text.
$isAssetLookup = static fn (array $f): bool => $f['type'] === 'Lookup'
    && ! (json_decode($f['options'] ?? '[]', true) ?: [])
    && preg_match('/asset|device/i', (string) $f['label']);
$inputCls = 'w-full h-9 px-2.5 rounded-lg border border-line bg-white text-[13px] placeholder:text-faint focus:border-brand';
?>
<div class="max-w-[720px] mx-auto px-5 py-8 fade-in">
  <a href="<?= site_url('portal') ?>" class="inline-flex items-center gap-1 text-[13px] text-muted hover:text-ink mb-4"><?= th_icon('back', 'w-3.5 h-3.5') ?> <?= lang('Nav.portal.home') ?></a>
  <h1 class="font-display text-[24px] font-semibold"><?= lang('Portal.new.title') ?></h1>
  <p class="text-[13px] text-muted mt-1"><?= lang('Portal.new.intro') ?></p>

  <form method="post" action="<?= site_url('portal/new') ?>" enctype="multipart/form-data" class="bg-white border border-line rounded-xl shadow-card p-5 mt-5 grid sm:grid-cols-2 gap-4">
    <?= csrf_field() ?>
    <div class="sm:col-span-2">
      <label for="new-subject" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Portal.new.subject') ?><span class="text-alert"> *</span></label>
      <input id="new-subject" name="subject" required placeholder="<?= esc(lang('Portal.new.subjectPlaceholder'), 'attr') ?>" autocomplete="off" value="<?= esc((string) old('subject'), 'attr') ?>"
             data-kb-suggest="<?= site_url('portal/kb/suggest') ?>"
             class="<?= $inputCls ?>">
      <?php // Filled as they type; an answer here saves them raising anything. ?>
      <div data-kb-results class="mt-2 empty:mt-0"></div>
    </div>
    <div>
      <label for="new-category" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Portal.new.area') ?><span class="text-alert"> *</span></label>
      <?php $oldCat = (string) old('category'); ?>
      <select id="new-category" name="category" required class="<?= $inputCls ?>">
        <option value="" disabled<?= in_array($oldCat, th_categories(), true) ? '' : ' selected' ?>><?= lang('Portal.new.areaChoose') ?></option>
        <?php foreach (th_categories() as $c): ?><option<?= $oldCat === $c ? ' selected' : '' ?>><?= esc($c) ?></option><?php endforeach ?>
      </select>
    </div>
    <div>
      <label for="new-priority" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Portal.new.impact') ?></label>
      <?php $oldPri = (string) (old('priority') ?: 'Medium'); ?>
      <select id="new-priority" name="priority" class="<?= $inputCls ?>">
        <?php foreach (['Low' => lang('Portal.new.impactLow'), 'Medium' => lang('Portal.new.impactMedium'), 'High' => lang('Portal.new.impactHigh'), 'Urgent' => lang('Portal.new.impactUrgent')] as $v => $l): ?>
        <option value="<?= $v ?>"<?= $oldPri === $v ? ' selected' : '' ?>><?= $l ?></option>
        <?php endforeach ?>
      </select>
    </div>
    <?php foreach ($customFields as $f):
      $cfName = 'cf_' . $f['id'];
      $cfOld  = old($cfName);
      if ($isAssetLookup($f)):
        $req = (int) $f['required'] === 1;
        // Required fields need a non-empty answer, so "not sure" carries text there.
        // The stored value stays English (agents read it); only the option label is translated.
        $notSure = 'Not listed / not sure';
        $notSureLabel = lang('Portal.new.notSure');
        if (! $myAssets):
          // Nothing assigned to them: nothing useful to pick, so the field is hidden.
          if ($req): ?><input type="hidden" name="<?= $cfName ?>" value="<?= esc($notSure, 'attr') ?>"><?php endif;
          continue;
        endif ?>
    <div>
      <label for="f-<?= $cfName ?>" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= esc($f['label']) ?><?= $req ? '<span class="text-alert"> *</span>' : '' ?></label>
      <select id="f-<?= $cfName ?>" name="<?= $cfName ?>" class="<?= $inputCls ?>">
        <optgroup label="<?= esc(lang('Portal.new.myDevices'), 'attr') ?>">
          <?php foreach ($myAssets as $a): $v = $a['name'] . ' (' . $a['tag'] . ')'; ?>
          <option value="<?= esc($v, 'attr') ?>"<?= (string) $cfOld === $v ? ' selected' : '' ?>><?= esc($a['name']) ?> · <?= esc($a['model'] ?: $a['type']) ?></option>
          <?php endforeach ?>
        </optgroup>
        <option value="<?= $req ? esc($notSure, 'attr') : '' ?>"<?= $cfOld === null || (string) $cfOld === '' || (string) $cfOld === $notSure ? ' selected' : '' ?>><?= esc($notSureLabel) ?></option>
      </select>
    </div>
      <?php elseif ($f['type'] === 'Paragraph'): ?><div class="sm:col-span-2"><?= th_custom_field($f, $cfOld === null ? null : (string) $cfOld) ?></div>
      <?php else: ?><?= th_custom_field($f, $cfOld === null ? null : (string) $cfOld) ?><?php endif ?>
    <?php endforeach ?>
    <div class="sm:col-span-2">
      <label for="new-body" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Portal.new.details') ?><span class="text-alert"> *</span></label>
      <textarea id="new-body" name="body" rows="6" required placeholder="<?= esc(lang('Portal.new.detailsPlaceholder'), 'attr') ?>"
        class="w-full px-2.5 py-2 rounded-lg border border-line bg-white text-[13px] leading-relaxed placeholder:text-faint focus:border-brand"><?= esc((string) old('body')) ?></textarea>
    </div>
    <div class="sm:col-span-2">
      <label for="new-files" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Portal.new.attach') ?></label>
      <?php // The file input covers the whole zone (invisibly), so a click opens the picker and a drop lands in it.
            // app.js [data-file-count] writes the count into the first <span> beside the input. ?>
      <div class="relative flex flex-wrap items-center gap-x-3 gap-y-1 rounded-lg border border-dashed border-line bg-canvas px-3 py-3 hover:border-brand-100 focus-within:border-brand transition">
        <input id="new-files" type="file" name="files[]" multiple data-file-count aria-describedby="new-files-hint" class="absolute inset-0 w-full h-full opacity-0 cursor-pointer">
        <span class="order-last ml-auto font-mono text-[12px] text-ink-500" aria-live="polite"></span>
        <span class="inline-flex items-center gap-1.5 h-8 px-3 rounded-lg border border-line bg-white text-[13px] font-medium text-ink-500" aria-hidden="true"><?= th_icon('clip', 'w-3.5 h-3.5') ?><?= lang('Portal.new.chooseFiles') ?></span>
        <span class="text-[13px] text-muted" aria-hidden="true"><?= lang('Portal.new.dropHere') ?></span>
      </div>
      <p id="new-files-hint" class="text-[12px] text-faint mt-1"><?= lang('Portal.new.filesHint') ?></p>
    </div>
    <div class="sm:col-span-2 flex flex-wrap items-center gap-2 pt-1">
      <div class="flex-1"></div>
      <a href="<?= site_url('portal') ?>" class="h-9 px-3.5 rounded-lg border border-line text-[13px] font-medium text-ink-500 hover:bg-canvas inline-flex items-center"><?= lang('Common.btn.cancel') ?></a>
      <button type="submit" class="h-9 px-4 rounded-lg bg-brand hover:bg-brand-600 text-white text-[13px] font-semibold"><?= lang('Portal.new.send') ?></button>
    </div>
  </form>

  <p class="text-[13px] text-muted mt-4"><?= lang('Portal.new.beforeSend', ['<a href="' . site_url('portal/kb') . '" class="text-brand font-medium hover:underline">' . esc(lang('Portal.new.checkKb')) . '</a>']) ?></p>
</div>
<?= $this->endSection() ?>
