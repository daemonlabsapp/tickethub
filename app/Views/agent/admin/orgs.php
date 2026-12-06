<?php
/** @var array $orgs @var array $orgMembers @var bool $orgsReady @var string $inputCls */
$orgFields = static function (array $o = []) use ($inputCls) {
    return '<div class="grid sm:grid-cols-2 gap-3.5">'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Common.label.name') . '<span class="text-alert"> *</span></span>'
        . '<input name="name" required value="' . esc($o['name'] ?? '', 'attr') . '" class="' . $inputCls . '"></label>'
        . '<div><label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.orgs.field.domain') . '</span>'
        . '<input name="domain" value="' . esc($o['domain'] ?? '', 'attr') . '" placeholder="example.com" class="' . $inputCls . ' font-mono text-[12px]">'
        . '</label><p class="text-[12px] text-faint mt-1">' . lang('Admin.orgs.field.domainHelp') . '</p></div>'
        . '<label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.orgs.field.notes') . '</span>'
        . '<textarea name="notes" rows="2" class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] leading-relaxed focus:border-brand">' . esc($o['notes'] ?? '') . '</textarea></label>'
        . '<div class="sm:col-span-2"><label class="inline-flex items-center gap-2 text-[13px] font-medium text-ink">'
        . '<input type="checkbox" role="switch" name="share_tickets" value="1"' . (! empty($o['share_tickets']) ? ' checked' : '') . ' class="w-[15px] h-[15px] rounded-sm border-line">'
        . lang('Admin.orgs.field.share') . '</label>'
        . '<p class="text-[12px] text-faint mt-1 ml-[23px]">' . lang('Admin.orgs.field.shareHelp') . '</p></div>'
        . '<label class="sm:col-span-2 inline-flex items-center gap-2 text-[13px] text-ink-500">'
        . '<input type="checkbox" name="auto_assign" value="1" checked class="w-[15px] h-[15px] rounded-sm border-line">'
        . lang('Admin.orgs.field.autoAssign') . '</label>'
        . '</div>';
};
?>
<?php if (! $orgsReady): ?>
<?= th_card('<div class="p-4 text-[13px] text-muted">' . lang('Admin.orgs.migrate', ['<code class="font-mono">php spark migrate</code>']) . '</div>') ?>
<?php else: ?>
<?= th_card(
    th_card_head(esc(lang('Admin.orgs.label')), th_btn(esc(lang('Admin.orgs.new')), 'data-modal="addOrg"', 'brand', 'plus'))
    . th_table(th_table_head([[lang('Admin.orgs.col.org'), 'flex-1'], [lang('Admin.orgs.col.domain'), 'w-[200px]'], [lang('Admin.orgs.col.sharing'), 'w-[120px]'], [lang('Admin.orgs.col.members'), 'w-[80px] text-right'], ['', 'w-[70px]']]),
        implode('', array_map(static function ($o) use ($orgMembers) {
            return '<div role="row" class="flex flex-wrap md:flex-nowrap items-center gap-3 px-4 py-2.5 border-b border-line last:border-0">'
                . '<div role="cell" class="flex-1 min-w-0"><div class="text-[13px] font-medium text-ink truncate">' . esc($o['name']) . '</div>'
                . ($o['notes'] ? '<div class="text-[12px] text-faint truncate">' . esc($o['notes']) . '</div>' : '') . '</div>'
                . '<span role="cell" class="w-[200px] font-mono text-[12px] text-muted truncate">' . ($o['domain'] ? '@' . esc($o['domain']) : '—') . '</span>'
                . '<span role="cell" class="w-[120px]">' . (! empty($o['share_tickets'])
                    ? '<span class="inline-flex items-center h-[20px] px-1.5 rounded-sm border text-[11px] font-semibold bg-brand-50 text-brand border-brand-100" title="' . esc(lang('Admin.orgs.field.share'), 'attr') . '">' . lang('Admin.orgs.shared') . '</span>'
                    : '<span class="text-[12px] text-faint">' . lang('Admin.orgs.ownOnly') . '</span>') . '</span>'
                . '<span role="cell" class="w-[80px] text-right font-mono text-[12px] text-muted">' . ($orgMembers[(int) $o['id']] ?? 0) . '</span>'
                . '<span role="cell" class="w-[70px] flex justify-end">' . th_btn(lang('Common.btn.edit'), 'data-modal="editOrg-' . $o['id'] . '" aria-label="' . esc(lang('Admin.orgs.editNamed', [$o['name']]), 'attr') . '"', 'ghost', 'edit') . '</span>'
                . '</div>';
        }, $orgs)), lang('Admin.orgs.label'), th_empty('home', lang('Admin.orgs.emptyTitle'), lang('Admin.orgs.emptyBody')))
) ?>

<template id="tpl-addOrg">
  <form method="post" action="<?= site_url('app/admin/orgs') ?>" data-modal-title="<?= esc(lang('Admin.orgs.new'), 'attr') ?>" data-submit="<?= esc(lang('Admin.orgs.create'), 'attr') ?>">
    <?= csrf_field() ?>
    <?= $orgFields() ?>
  </form>
</template>

<?php foreach ($orgs as $o): ?>
<template id="tpl-editOrg-<?= $o['id'] ?>">
  <div data-modal-title="<?= esc(lang('Admin.orgs.editNamed', [$o['name']]), 'attr') ?>" data-modal-sub="<?= esc(lang('Admin.orgs.memberCount', [(int) ($orgMembers[(int) $o['id']] ?? 0)]), 'attr') ?>" data-submit="<?= esc(lang('Common.btn.save'), 'attr') ?>">
    <form method="post" action="<?= site_url('app/admin/orgs/' . $o['id']) ?>" data-primary>
      <?= csrf_field() ?>
      <?= $orgFields($o) ?>
    </form>
    <form method="post" action="<?= site_url('app/admin/orgs/' . $o['id'] . '/delete') ?>" class="mt-3 pt-1"
          data-confirm="<?= esc(lang('Admin.orgs.deleteConfirm', [$o['name']]), 'attr') ?>" data-confirm-label="<?= esc(lang('Admin.orgs.delete'), 'attr') ?>" data-confirm-title="<?= esc(lang('Admin.orgs.deleteTitle'), 'attr') ?>">
      <?= csrf_field() ?>
      <?= th_btn(lang('Admin.orgs.delete'), 'type="submit"', 'danger', 'trash') ?>
    </form>
  </div>
</template>
<?php endforeach ?>
<?php endif ?>
