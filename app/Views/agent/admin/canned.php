<?php
/* Admin → Canned responses. Vars from CannedController::tabData(): cannedRows, cannedScoped, cannedOwners; plus groups, me. */
$groupsById = [];
foreach ($groups as $g) {
    $groupsById[(int) $g['id']] = $g['name'];
}
$scopeChip = static function (array $c) use ($groupsById, $cannedOwners): string {
    $scope = $c['scope'] ?? 'global';
    if ($scope === 'group') {
        return '<span class="inline-flex h-[20px] px-1.5 rounded-sm border text-[11px] font-semibold bg-violet-50 text-violet border-violet/20">' . esc($groupsById[(int) $c['group_id']] ?? lang('Admin.canned.scope.group')) . '</span>';
    }
    if ($scope === 'personal') {
        return '<span class="inline-flex h-[20px] px-1.5 rounded-sm border text-[11px] font-semibold bg-canvas text-muted border-line">' . esc($cannedOwners[(int) $c['owner_id']] ?? lang('Admin.canned.scope.personal')) . '</span>';
    }

    return '<span class="inline-flex h-[20px] px-1.5 rounded-sm border text-[11px] font-semibold bg-brand-50 text-brand border-brand-100">' . lang('Admin.canned.scope.global') . '</span>';
};
$inputCls = 'w-full h-9 px-2.5 rounded-lg border border-line bg-white text-[13px] placeholder:text-faint focus:border-brand';
$formFields = static function (array $c = []) use ($groups, $inputCls): string {
    $scope = $c['scope'] ?? 'global';
    $html = '<div class="grid sm:grid-cols-2 gap-3.5">'
        . '<label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.canned.field.title') . '<span class="text-alert"> *</span></span>'
        . '<input name="title" required maxlength="80" value="' . esc($c['title'] ?? '', 'attr') . '" class="' . $inputCls . '"></label>'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.canned.field.who') . '</span>'
        . '<select name="scope" class="' . $inputCls . '">'
        . '<option value="global"' . ($scope === 'global' ? ' selected' : '') . '>' . lang('Admin.canned.field.everyone') . '</option>'
        . '<option value="group"' . ($scope === 'group' ? ' selected' : '') . '>' . lang('Admin.canned.field.oneGroup') . '</option></select></label>'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.canned.field.group') . ' <span class="text-faint font-normal">' . lang('Admin.canned.field.groupNote') . '</span></span>'
        . '<select name="group_id" class="' . $inputCls . '"><option value="">—</option>';
    foreach ($groups as $g) {
        $html .= '<option value="' . $g['id'] . '"' . ((int) ($c['group_id'] ?? 0) === (int) $g['id'] ? ' selected' : '') . '>' . esc($g['name']) . '</option>';
    }
    $html .= '</select></label>'
        . '<div><label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.canned.field.shortcut') . '</span>'
        . '<span class="flex items-center h-9 rounded-lg border border-line bg-white text-[13px] focus-within:border-brand"><span class="pl-2.5 text-faint font-mono" aria-hidden="true">/</span>'
        . '<input name="shortcut" maxlength="40" value="' . esc($c['shortcut'] ?? '', 'attr') . '" placeholder="reset" class="flex-1 min-w-0 h-full px-1.5 rounded-r-lg border-0 text-[13px] font-mono focus:ring-0"></span></label>'
        . '<p class="text-[12px] text-faint mt-1">' . lang('Admin.canned.field.shortcutHint') . '</p></div>'
        . '<div class="sm:col-span-2"><label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.canned.field.body') . '<span class="text-alert"> *</span></span>'
        . '<textarea name="body" rows="7" required class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] leading-relaxed focus:border-brand">' . esc($c['body'] ?? '') . '</textarea>'
        . '</label><p class="text-[12px] text-faint mt-1 leading-relaxed">' . lang('Admin.canned.field.bodyHint') . ' <code class="font-mono">{{requester_first_name}}</code> <code class="font-mono">{{requester_name}}</code> <code class="font-mono">{{agent_name}}</code> <code class="font-mono">{{ticket_code}}</code> <code class="font-mono">{{ticket_subject}}</code></p></div>'
        . '</div>';

    return $html;
};
?>
<?php if (! $cannedScoped): ?>
<div class="mb-3 rounded-xl border border-signal-100 bg-signal-50 p-3.5 text-[13px] text-signal-text"><?= lang('Admin.canned.migrate', ['<code class="font-mono">php spark migrate</code>']) ?></div>
<?php endif ?>

<?= th_card(
    th_card_head(esc(lang('Admin.canned.label')), th_btn(esc(lang('Admin.canned.add')), 'data-modal="addCanned"', 'brand', 'plus'))
    . '<div class="px-4 py-2.5 bg-canvas border-b border-line text-[12px] text-muted">' . lang('Admin.canned.intro') . '</div>'
    . th_table(th_table_head([[lang('Admin.canned.col.response'), 'flex-1'], [lang('Admin.canned.col.scope'), 'w-[150px]'], [lang('Admin.canned.field.shortcut'), 'w-[120px]'], ['', 'w-[150px] text-right']]),
    implode('', array_map(static function ($c) use ($scopeChip, $cannedScoped) {
        $personal = ($c['scope'] ?? 'global') === 'personal';

        return '<div role="row" class="flex flex-wrap md:flex-nowrap items-center gap-3 px-4 py-2.5 border-b border-line last:border-0">'
            . '<div role="cell" class="flex-1 min-w-0"><div class="text-[13px] font-medium text-ink truncate">' . esc($c['title']) . '</div>'
            . '<div class="text-[12px] text-muted truncate">' . esc(mb_substr(preg_replace('/\s+/', ' ', $c['body']), 0, 110)) . '</div></div>'
            . '<span role="cell" class="w-[150px]">' . $scopeChip($c) . '</span>'
            . '<span role="cell" class="w-[120px] min-w-0 truncate font-mono text-[12px] text-ink-500">' . (! empty($c['shortcut']) ? '/' . esc($c['shortcut']) : '<span class="text-faint">—</span>') . '</span>'
            . '<span role="cell" class="w-[150px] flex items-center justify-end gap-1.5">'
            . ($personal ? '<span class="text-[12px] text-faint">' . lang('Admin.canned.agentManaged') . '</span>' : th_btn(lang('Common.btn.edit'), 'data-modal="editCanned-' . $c['id'] . '" aria-label="' . esc(lang('Admin.canned.editNamed', [$c['title']]), 'attr') . '"', 'ghost', 'edit'))
            . '<form method="post" action="' . site_url('app/admin/canned/' . $c['id'] . '/delete') . '" data-confirm="' . esc(lang('Admin.canned.removeConfirm', [$c['title']]), 'attr') . '" data-confirm-label="' . esc(lang('Common.btn.remove'), 'attr') . '" data-confirm-title="' . esc(lang('Admin.canned.removeTitle'), 'attr') . '">' . csrf_field()
            . '<button type="submit" class="w-8 h-8 grid place-items-center rounded-lg text-faint hover:text-alert hover:bg-alert-50" title="' . esc(lang('Common.btn.remove'), 'attr') . '" aria-label="' . esc(lang('Admin.canned.removeNamed', [$c['title']]), 'attr') . '">' . th_icon('trash', 'w-3.5 h-3.5') . '</button></form>'
            . '</span></div>';
    }, $cannedRows)), lang('Admin.canned.label'), th_empty('note', lang('Admin.canned.emptyTitle'), lang('Admin.canned.emptyBody')))
) ?>

<template id="tpl-addCanned">
  <form method="post" action="<?= site_url('app/admin/canned') ?>" data-modal-title="<?= esc(lang('Admin.canned.new'), 'attr') ?>" data-modal-width="max-w-2xl" data-submit="<?= esc(lang('Admin.canned.add'), 'attr') ?>">
    <?= csrf_field() ?>
    <?= $formFields() ?>
  </form>
</template>
<?php foreach ($cannedRows as $c): if (($c['scope'] ?? 'global') === 'personal') { continue; } ?>
<template id="tpl-editCanned-<?= $c['id'] ?>">
  <form method="post" action="<?= site_url('app/admin/canned/' . $c['id']) ?>" data-modal-title="<?= esc(lang('Admin.canned.edit'), 'attr') ?>" data-modal-width="max-w-2xl" data-submit="<?= esc(lang('Common.btn.save'), 'attr') ?>">
    <?= csrf_field() ?>
    <?= $formFields($c) ?>
  </form>
</template>
<?php endforeach ?>
