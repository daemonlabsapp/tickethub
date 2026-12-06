<?php /* Canned-response picker for the reply box. The list is loaded by editor.js from app/canned.json
         (global + the agent's group + their own). "Save as response" files the current draft as a personal one. */ ?>
<?php helper('i18n'); ?>
<div data-canned-picker class="relative flex items-center gap-1"
  data-load-failed="<?= esc(lang('Modals.canned.loadFailed'), 'attr') ?>" data-no-match="<?= esc(lang('Modals.canned.noMatch'), 'attr') ?>"
  data-empty="<?= esc(lang('Modals.canned.empty'), 'attr') ?>" data-scope-mine="<?= esc(lang('Modals.canned.scopeMine'), 'attr') ?>"
  data-scope-team="<?= esc(lang('Modals.canned.scopeTeam'), 'attr') ?>" data-scope-global="<?= esc(lang('Modals.canned.scopeGlobal'), 'attr') ?>"
  data-remove-title="<?= esc(lang('Modals.canned.removeTitle'), 'attr') ?>" data-remove-confirm="<?= esc(lang('Modals.canned.removeConfirm'), 'attr') ?>"
  data-no-shortcut="<?= esc(lang('Modals.canned.noShortcut'), 'attr') ?>">
  <button type="button" data-canned-toggle aria-haspopup="true" class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border border-line bg-white text-[12px] font-medium text-ink-500 hover:bg-canvas" title="<?= esc(lang('Modals.canned.insertTitle'), 'attr') ?>">
    <?= th_icon('note', 'w-3.5 h-3.5 text-faint') ?><?= lang('Modals.canned.insert') ?><?= th_icon('down', 'w-3 h-3 text-faint') ?></button>
  <?php if (! empty($cannedScoped)): ?>
  <button type="button" data-modal="saveCanned" aria-label="<?= esc(lang('Modals.canned.save'), 'attr') ?>" class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border border-line bg-white text-[12px] font-medium text-ink-500 hover:bg-canvas" title="<?= esc(lang('Modals.canned.saveTitle'), 'attr') ?>">
    <?= th_icon('plus', 'w-3.5 h-3.5 text-faint') ?><span class="hidden sm:inline"><?= lang('Modals.canned.save') ?></span></button>
  <?php endif ?>
  <div data-canned-pop class="hidden absolute right-0 top-9 z-30 w-[360px] max-w-[92vw] bg-white border border-line rounded-xl shadow-pop overflow-hidden">
    <div class="p-2 border-b border-line">
      <input data-canned-search placeholder="<?= esc(lang('Modals.canned.search'), 'attr') ?>" autocomplete="off" aria-label="<?= esc(lang('Modals.canned.searchLabel'), 'attr') ?>"
        class="w-full h-8 px-2.5 rounded-lg border border-line bg-canvas text-[13px] placeholder:text-faint focus:bg-white">
    </div>
    <div data-canned-list class="max-h-[300px] overflow-y-auto divide-y divide-line"></div>
    <div class="px-3 py-2 bg-canvas border-t border-line text-[11px] text-faint flex items-center gap-2">
      <span><?= lang('Modals.canned.help', ['placeholder' => '<code class="font-mono">{{requester_first_name}}</code>']) ?></span>
    </div>
  </div>
</div>

<?php if (! empty($cannedScoped)): ?>
<template id="tpl-saveCanned">
  <form method="post" action="<?= site_url('app/canned') ?>" data-modal-title="<?= esc(lang('Modals.canned.modalTitle'), 'attr') ?>" data-modal-sub="<?= esc(lang('Modals.canned.modalSub', ['placeholders' => '{{requester_first_name}} {{requester_name}} {{agent_name}} {{ticket_code}} {{ticket_subject}}']), 'attr') ?>" data-submit="<?= esc(lang('Modals.canned.modalSubmit'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-[1fr_150px] gap-3.5">
      <div><label for="m-saveCanned-title" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Modals.canned.title') ?><span class="text-alert"> *</span></label>
        <input id="m-saveCanned-title" name="title" required maxlength="80" placeholder="<?= esc(lang('Modals.canned.titlePlaceholder'), 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div><label for="m-saveCanned-shortcut" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Modals.canned.shortcut') ?></label>
        <div class="flex items-center h-9 rounded-lg border border-line text-[13px] focus-within:border-brand"><span class="pl-2.5 text-faint font-mono" aria-hidden="true">/</span>
          <input id="m-saveCanned-shortcut" name="shortcut" maxlength="40" placeholder="<?= esc(lang('Modals.canned.shortcutPlaceholder'), 'attr') ?>" class="flex-1 min-w-0 h-full px-1.5 rounded-r-lg border-0 text-[13px] font-mono focus:ring-0"></div></div>
      <div class="sm:col-span-2"><label for="m-saveCanned-body" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Modals.canned.body') ?><span class="text-alert"> *</span></label>
        <textarea id="m-saveCanned-body" name="body" rows="6" required class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] leading-relaxed focus:border-brand"></textarea></div>
    </div>
  </form>
</template>
<?php endif ?>
