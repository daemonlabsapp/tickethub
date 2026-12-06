<?php helper('i18n'); ?>
<form method="post" action="<?= site_url('app/assets/' . $a['id']) ?>" data-modal-title="<?= esc(lang('Assets.edit.title', [$a['name']]), 'attr') ?>" data-modal-sub="<?= esc($a['tag'], 'attr') ?>" data-modal-width="max-w-lg" data-submit="<?= esc(lang('Assets.edit.submit'), 'attr') ?>">
  <?= csrf_field() ?>
  <div class="grid sm:grid-cols-2 gap-3.5">
    <div class="sm:col-span-2"><label for="ae-name" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Assets.field.name') ?><span class="text-alert"> *</span></label>
      <input id="ae-name" name="name" required value="<?= esc($a['name'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
    <div><label for="ae-type" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Assets.field.type') ?></label>
      <select id="ae-type" name="type" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
        <?php foreach (array_keys(TH_ASSET_ICON) as $t): ?><option value="<?= esc($t, 'attr') ?>" <?= $a['type'] === $t ? 'selected' : '' ?>><?= esc(th_t('Assets.type.' . $t, $t)) ?></option><?php endforeach ?>
      </select></div>
    <div><label for="ae-status" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Assets.field.status') ?></label>
      <select id="ae-status" name="status" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
        <?php foreach (array_keys(TH_ASSET_STATUS) as $s): ?><option value="<?= esc($s, 'attr') ?>" <?= $a['status'] === $s ? 'selected' : '' ?>><?= esc(th_t('Common.assetStatus.' . $s, $s)) ?></option><?php endforeach ?>
      </select></div>
    <div><label for="ae-model" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Assets.field.model') ?></label>
      <input id="ae-model" name="model" value="<?= esc($a['model'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
    <div><label for="ae-serial" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Assets.field.serial') ?></label>
      <input id="ae-serial" name="serial" value="<?= esc($a['serial'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] font-mono focus:border-brand"></div>
    <div><label for="ae-site" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Assets.field.site') ?></label>
      <select id="ae-site" name="site" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
        <?php foreach (array_unique(array_merge(TH_SITES, ['—', $a['site']])) as $s): ?><option <?= $a['site'] === $s ? 'selected' : '' ?>><?= esc($s) ?></option><?php endforeach ?>
      </select></div>
    <div><label for="ae-os" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Assets.field.os') ?></label>
      <input id="ae-os" name="os" value="<?= esc($a['os'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
    <div><label for="ae-user" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Assets.field.assignedTo') ?></label>
      <select id="ae-user" name="user_id" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
        <option value=""><?= lang('Assets.edit.nobody') ?></option>
        <?php foreach ($people as $u): ?><option value="<?= $u['id'] ?>" <?= (int) $a['user_id'] === (int) $u['id'] ? 'selected' : '' ?>><?= esc($u['name']) ?><?= $u['dept'] ? ' — ' . esc($u['dept']) : '' ?></option><?php endforeach ?>
      </select>
      <p class="text-[12px] text-faint mt-1"><?= lang('Assets.edit.reassignHint', ['<span class="text-ink-500">' . esc(lang('Assets.edit.reassign')) . '</span>']) ?></p></div>
    <div><label for="ae-warranty" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Assets.field.warranty') ?></label>
      <input id="ae-warranty" name="warranty_until" type="date" value="<?= $a['warranty_until'] ? date('Y-m-d', strtotime($a['warranty_until'])) : '' ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] font-mono focus:border-brand"></div>
  </div>
</form>
