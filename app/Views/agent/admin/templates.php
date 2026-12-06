<?php
/* Admin → Ticket templates. Vars from TemplatesController::tabData(): tplRows, recurringRows, tplReady, tplRequesters;
   plus groups, agents, settings, me from admin.php. */
helper('i18n'); // th_ui() translates stored type/priority values
$inputCls = 'w-full h-9 px-2.5 rounded-lg border border-line bg-white text-[13px] placeholder:text-faint focus:border-brand';
$groupsById = [];
foreach ($groups as $g) {
    $groupsById[(int) $g['id']] = $g['name'];
}
$agentsById = [];
foreach ($agents as $a) {
    $agentsById[(int) $a['id']] = $a['name'];
}
$appTz = $settings['app_timezone'] ?? 'UTC';
$weekdays = array_map(static fn ($d) => lang('Admin.templates.weekday.' . $d), ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat']);

$tplFields = static function (array $t = []) use ($groups, $agents, $inputCls): string {
    $opt = static fn (array $list, $cur, $labelKey = 'name') => implode('', array_map(
        static fn ($x) => '<option value="' . $x['id'] . '"' . ((int) $cur === (int) $x['id'] ? ' selected' : '') . '>' . esc($x[$labelKey]) . '</option>',
        $list
    ));
    $sel = static fn (array $opts, string $cur, ?string $labels = null) => implode('', array_map(static fn ($o) => '<option' . ($labels !== null ? ' value="' . esc($o, 'attr') . '"' : '') . ($o === $cur ? ' selected' : '') . '>' . ($labels !== null ? esc(th_ui($labels . $o, $o)) : $o) . '</option>', $opts));
    $tasks = implode("\n", json_decode((string) ($t['tasks'] ?? '[]'), true) ?: []);

    return '<div class="grid sm:grid-cols-2 gap-3.5">'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.templates.field.name') . '<span class="text-alert"> *</span></span>'
        . '<input name="name" required maxlength="100" value="' . esc($t['name'] ?? '', 'attr') . '" placeholder="' . esc(lang('Admin.templates.field.namePlaceholder'), 'attr') . '" class="' . $inputCls . '"></label>'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.templates.field.subject') . '<span class="text-alert"> *</span></span>'
        . '<input name="subject" required maxlength="250" value="' . esc($t['subject'] ?? '', 'attr') . '" class="' . $inputCls . '"></label>'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.templates.field.type') . '</span><select name="type" class="' . $inputCls . '">' . $sel(['Incident', 'Service request'], $t['type'] ?? 'Incident', 'Common.type.') . '</select></label>'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.templates.field.priority') . '</span><select name="priority" class="' . $inputCls . '">' . $sel(array_keys(TH_PRIORITY), $t['priority'] ?? 'Medium', 'Common.priority.') . '</select></label>'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.templates.field.category') . '</span><select name="category" class="' . $inputCls . '">' . $sel(array_map('esc', th_categories()), esc($t['category'] ?? \App\Libraries\TicketValues::defaultCategory())) . '</select></label>'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.templates.field.group') . '</span><select name="group_id" class="' . $inputCls . '"><option value="">' . lang('Admin.templates.field.groupAuto') . '</option>' . $opt($groups, $t['group_id'] ?? 0) . '</select></label>'
        . '<label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.templates.field.assign') . '</span><select name="agent_id" class="' . $inputCls . '"><option value="">' . lang('Admin.templates.field.unassigned') . '</option>' . $opt($agents, $t['agent_id'] ?? 0) . '</select></label>'
        . '<label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.templates.field.description') . '<span class="text-alert"> *</span></span>'
        . '<textarea name="body" rows="5" required class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] leading-relaxed focus:border-brand">' . esc($t['body'] ?? '') . '</textarea></label>'
        . '<label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.templates.field.tasks') . ' <span class="text-faint font-normal">' . lang('Admin.templates.field.tasksNote') . '</span></span>'
        . '<textarea name="tasks" rows="4" placeholder="' . esc(lang('Admin.templates.field.tasksPlaceholder'), 'attr') . '" class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] leading-relaxed placeholder:text-faint focus:border-brand">' . esc($tasks) . '</textarea></label>'
        . '</div>';
};

$recFields = static function (array $r = []) use ($tplRows, $tplRequesters, $inputCls, $appTz, $weekdays): string {
    $every = $r['every'] ?? 'week';
    $html = '<div class="grid sm:grid-cols-2 gap-3.5">'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.templates.rec.template') . '<span class="text-alert"> *</span></span><select name="template_id" required class="' . $inputCls . '">';
    foreach ($tplRows as $t) {
        $html .= '<option value="' . $t['id'] . '"' . ((int) ($r['template_id'] ?? 0) === (int) $t['id'] ? ' selected' : '') . '>' . esc($t['name']) . '</option>';
    }
    $html .= '</select></label>'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.templates.rec.onBehalf') . '<span class="text-alert"> *</span></span><select name="requester_id" required class="' . $inputCls . '">';
    foreach ($tplRequesters as $u) {
        $html .= '<option value="' . $u['id'] . '"' . ((int) ($r['requester_id'] ?? 0) === (int) $u['id'] ? ' selected' : '') . '>' . esc($u['name']) . ($u['dept'] ? ' — ' . esc($u['dept']) : '') . '</option>';
    }
    $html .= '</select></label>'
        . '<div role="group" aria-label="' . esc(lang('Admin.templates.rec.repeat'), 'attr') . '"><span class="block text-[12px] font-medium text-ink-500 mb-1.5" aria-hidden="true">' . lang('Admin.templates.rec.repeat') . '</span><div class="flex gap-2">'
        . '<input name="interval" type="number" min="1" max="52" aria-label="' . esc(lang('Admin.templates.rec.repeatNumber'), 'attr') . '" value="' . (int) ($r['interval'] ?? 1) . '" class="w-[70px] h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand">'
        . '<select name="every" aria-label="' . esc(lang('Admin.templates.rec.repeatUnit'), 'attr') . '" class="' . $inputCls . '">'
        . '<option value="day"' . ($every === 'day' ? ' selected' : '') . '>' . lang('Admin.templates.rec.days') . '</option>'
        . '<option value="week"' . ($every === 'week' ? ' selected' : '') . '>' . lang('Admin.templates.rec.weeks') . '</option>'
        . '<option value="month"' . ($every === 'month' ? ' selected' : '') . '>' . lang('Admin.templates.rec.months') . '</option></select></div></div>'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.templates.rec.at') . '</span>'
        . '<input name="at_time" type="time" value="' . esc(substr((string) ($r['at_time'] ?? '09:00'), 0, 5), 'attr') . '" class="' . $inputCls . '"></label>'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.templates.rec.weekday') . ' <span class="text-faint font-normal">' . lang('Admin.templates.rec.weekly') . '</span></span><select name="weekday" class="' . $inputCls . '"><option value="">' . lang('Admin.templates.rec.sameDay') . '</option>';
    foreach ($weekdays as $i => $d) {
        $html .= '<option value="' . $i . '"' . (($r['weekday'] ?? '') !== '' && $r['weekday'] !== null && (int) $r['weekday'] === $i ? ' selected' : '') . '>' . esc($d) . '</option>';
    }
    $html .= '</select></label>'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.templates.rec.monthDay') . ' <span class="text-faint font-normal">' . lang('Admin.templates.rec.monthly') . '</span></span>'
        . '<input name="day_of_month" type="number" min="1" max="31" value="' . esc((string) ($r['day_of_month'] ?? ''), 'attr') . '" placeholder="' . esc(lang('Admin.templates.rec.monthDayPlaceholder'), 'attr') . '" class="' . $inputCls . '"></label>'
        . '<div class="sm:col-span-2"><label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.templates.rec.tz') . '</span>'
        . '<input name="tz" value="' . esc($r['tz'] ?? $appTz, 'attr') . '" list="th-tz-list" class="' . $inputCls . ' font-mono">'
        . '</label><p class="text-[12px] text-faint mt-1">' . lang('Admin.templates.rec.tzHint', ['<code class="font-mono">php spark tickets:cron</code>']) . '</p></div>'
        . '</div>';

    return $html;
};
?>
<?php if (! $tplReady): ?>
<div class="mb-3 rounded-xl border border-signal-100 bg-signal-50 p-3.5 text-[13px] text-signal-text"><?= lang('Admin.templates.migrate', ['<code class="font-mono">php spark migrate</code>']) ?></div>
<?php else: ?>

<?= th_card(
    th_card_head(esc(lang('Admin.templates.label')), th_btn(esc(lang('Admin.templates.add')), 'data-modal="addTemplate"', 'brand', 'plus'))
    . '<div class="px-4 py-2.5 bg-canvas border-b border-line text-[12px] text-muted">' . lang('Admin.templates.intro') . '</div>'
    . th_table(th_table_head([[lang('Admin.templates.col.template'), 'flex-1'], [lang('Admin.templates.col.typePriority'), 'w-[170px]'], [lang('Admin.templates.col.groupAssignee'), 'w-[190px]'], [lang('Admin.templates.col.tasks'), 'w-[60px] text-right'], ['', 'w-[110px] text-right']]),
    implode('', array_map(static function ($t) use ($groupsById, $agentsById) {
        $n = count(json_decode((string) ($t['tasks'] ?? '[]'), true) ?: []);

        return '<div role="row" class="flex flex-wrap md:flex-nowrap items-center gap-3 px-4 py-2.5 border-b border-line last:border-0">'
            . '<div role="cell" class="flex-1 min-w-0"><div class="text-[13px] font-medium text-ink truncate">' . esc($t['name']) . '</div>'
            . '<div class="text-[12px] text-muted truncate">' . esc($t['subject']) . '</div></div>'
            . '<span role="cell" class="w-[170px] text-[13px] text-muted">' . esc(th_ui('Common.type.' . $t['type'], $t['type'])) . ' · ' . esc(th_ui('Common.priority.' . $t['priority'], $t['priority'])) . '</span>'
            . '<span role="cell" class="w-[190px] text-[13px] text-muted truncate">' . esc($groupsById[(int) $t['group_id']] ?? lang('Admin.templates.autoRoute')) . ($t['agent_id'] ? ' / ' . esc($agentsById[(int) $t['agent_id']] ?? '?') : '') . '</span>'
            . '<span role="cell" class="w-[60px] text-right font-mono text-[12px] ' . ($n ? 'text-ink' : 'text-faint') . '">' . $n . '</span>'
            . '<span role="cell" class="w-[110px] flex items-center justify-end gap-1.5">' . th_btn(lang('Common.btn.edit'), 'data-modal="editTemplate-' . $t['id'] . '" aria-label="' . esc(lang('Admin.templates.editNamed', [$t['name']]), 'attr') . '"', 'ghost', 'edit')
            . '<form method="post" action="' . site_url('app/admin/ticket-templates/' . $t['id'] . '/delete') . '" data-confirm="' . esc(lang('Admin.templates.removeConfirm', [$t['name']]), 'attr') . '" data-confirm-label="' . esc(lang('Common.btn.remove'), 'attr') . '" data-confirm-title="' . esc(lang('Admin.templates.removeTitle'), 'attr') . '">' . csrf_field()
            . '<button type="submit" class="w-8 h-8 grid place-items-center rounded-lg text-faint hover:text-alert hover:bg-alert-50" title="' . esc(lang('Common.btn.remove'), 'attr') . '" aria-label="' . esc(lang('Admin.templates.removeNamed', [$t['name']]), 'attr') . '">' . th_icon('trash', 'w-3.5 h-3.5') . '</button></form></span>'
            . '</div>';
    }, $tplRows)), lang('Admin.templates.label'), th_empty('layers', lang('Admin.templates.emptyTitle'), lang('Admin.templates.emptyBody')))
) ?>

<div class="mt-4">
<?= th_card(
    th_card_head(esc(lang('Admin.templates.rec.title')), $tplRows ? th_btn(esc(lang('Admin.templates.rec.add')), 'data-modal="addRecurring"', 'brand', 'plus') : '<span class="text-[12px] text-faint">' . lang('Admin.templates.rec.needTemplate') . '</span>')
    . th_table(th_table_head([[lang('Admin.templates.rec.col.schedule'), 'flex-1'], [lang('Admin.templates.rec.col.next'), 'w-[170px]'], [lang('Admin.templates.rec.col.last'), 'w-[120px]'], [lang('Admin.templates.rec.col.on'), 'w-[130px] text-right']]),
    implode('', array_map(static function ($r) use ($weekdays) {
        $cadence = th_ui('Admin.templates.when.' . $r['every'], 'Every ' . $r['every'], [(int) $r['interval']]);
        $at      = substr((string) $r['at_time'], 0, 5);
        $when    = $r['every'] === 'week' && $r['weekday'] !== null && $r['weekday'] !== ''
            ? lang('Admin.templates.when.onWeekday', [$cadence, $at, $r['tz'], $weekdays[(int) $r['weekday'] % 7]])
            : ($r['every'] === 'month' && $r['day_of_month']
                ? lang('Admin.templates.when.onDay', [$cadence, $at, $r['tz'], (int) $r['day_of_month']])
                : lang('Admin.templates.when.at', [$cadence, $at, $r['tz']]));

        return '<div role="row" class="flex flex-wrap md:flex-nowrap items-center gap-3 px-4 py-2.5 border-b border-line last:border-0 ' . ((int) $r['active'] ? '' : 'opacity-60') . '">'
            . '<div role="cell" class="flex-1 min-w-0"><div class="text-[13px] font-medium text-ink truncate">' . esc($r['template_name']) . ' <span class="text-muted font-normal">' . esc(lang('Admin.templates.rec.for', [$r['requester_name'] ?? '?'])) . '</span></div>'
            . '<div class="text-[12px] text-muted truncate">' . esc($when) . '</div></div>'
            . '<span role="cell" class="w-[170px] text-[13px] text-ink-500" title="' . esc($r['next_run_at'], 'attr') . ' UTC">' . th_date($r['next_run_at']) . ' <span class="text-faint">(' . th_rel($r['next_run_at']) . ')</span></span>'
            . '<span role="cell" class="w-[120px] text-[13px] text-muted">' . ($r['last_run_at'] ? th_rel($r['last_run_at']) : '—') . '</span>'
            . '<span role="cell" class="w-[130px] flex items-center justify-end gap-1.5">' . th_toggle((bool) $r['active'], site_url('app/admin/recurring/' . $r['id'] . '/toggle'), lang('Admin.templates.rec.activeNamed', [$r['template_name'], $when]))
            . th_btn('', 'data-modal="editRecurring-' . $r['id'] . '" title="' . esc(lang('Common.btn.edit'), 'attr') . '" aria-label="' . esc(lang('Admin.templates.rec.editNamed', [$r['template_name']]), 'attr') . '"', 'ghost', 'edit')
            . '<form method="post" action="' . site_url('app/admin/recurring/' . $r['id'] . '/delete') . '" data-confirm="' . esc(lang('Admin.templates.rec.removeConfirm'), 'attr') . '" data-confirm-label="' . esc(lang('Common.btn.remove'), 'attr') . '" data-confirm-title="' . esc(lang('Admin.templates.rec.removeTitle'), 'attr') . '">' . csrf_field()
            . '<button type="submit" class="w-8 h-8 grid place-items-center rounded-lg text-faint hover:text-alert hover:bg-alert-50" title="' . esc(lang('Common.btn.remove'), 'attr') . '" aria-label="' . esc(lang('Admin.templates.rec.removeNamed', [$r['template_name']]), 'attr') . '">' . th_icon('trash', 'w-3.5 h-3.5') . '</button></form></span>'
            . '</div>';
    }, $recurringRows)), lang('Admin.templates.rec.title'), '<div class="px-4 py-6 text-[13px] text-muted">' . lang('Admin.templates.rec.empty') . '</div>')
) ?>
</div>

<datalist id="th-tz-list">
  <?php foreach (['UTC', 'America/Toronto', 'America/Vancouver', 'America/New_York', 'America/Chicago', 'America/Denver', 'America/Los_Angeles', 'Europe/London', 'Europe/Paris', 'Europe/Berlin', 'Asia/Kolkata', 'Asia/Singapore', 'Australia/Sydney'] as $z): ?>
  <option value="<?= $z ?>"><?php endforeach ?>
</datalist>

<template id="tpl-addTemplate">
  <form method="post" action="<?= site_url('app/admin/ticket-templates') ?>" data-modal-title="<?= esc(lang('Admin.templates.new'), 'attr') ?>" data-modal-width="max-w-2xl" data-submit="<?= esc(lang('Admin.templates.add'), 'attr') ?>">
    <?= csrf_field() ?><?= $tplFields() ?>
  </form>
</template>
<?php foreach ($tplRows as $t): ?>
<template id="tpl-editTemplate-<?= $t['id'] ?>">
  <form method="post" action="<?= site_url('app/admin/ticket-templates/' . $t['id']) ?>" data-modal-title="<?= esc(lang('Admin.templates.edit'), 'attr') ?>" data-modal-width="max-w-2xl" data-submit="<?= esc(lang('Common.btn.save'), 'attr') ?>">
    <?= csrf_field() ?><?= $tplFields($t) ?>
  </form>
</template>
<?php endforeach ?>

<template id="tpl-addRecurring">
  <form method="post" action="<?= site_url('app/admin/recurring') ?>" data-modal-title="<?= esc(lang('Admin.templates.rec.new'), 'attr') ?>" data-modal-sub="<?= esc(lang('Admin.templates.rec.newSub'), 'attr') ?>" data-modal-width="max-w-2xl" data-submit="<?= esc(lang('Admin.templates.rec.add'), 'attr') ?>">
    <?= csrf_field() ?><?= $recFields() ?>
  </form>
</template>
<?php foreach ($recurringRows as $r): ?>
<template id="tpl-editRecurring-<?= $r['id'] ?>">
  <form method="post" action="<?= site_url('app/admin/recurring/' . $r['id']) ?>" data-modal-title="<?= esc(lang('Admin.templates.rec.edit'), 'attr') ?>" data-modal-sub="<?= esc(lang('Admin.templates.rec.editSub'), 'attr') ?>" data-modal-width="max-w-2xl" data-submit="<?= esc(lang('Common.btn.save'), 'attr') ?>">
    <?= csrf_field() ?><?= $recFields($r) ?>
  </form>
</template>
<?php endforeach ?>
<?php endif ?>
