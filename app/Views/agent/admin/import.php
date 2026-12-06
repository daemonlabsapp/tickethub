<?php
/** @var ?array $importStage @var string $importShow @var bool $importMailOn @var string $inputCls */
use App\Libraries\UserImport;

$chipCls = [
    'create' => 'bg-brand-50 text-brand border-brand-100',
    'update' => 'bg-info-50 text-info border-info-100',
    'skip'   => 'bg-chip text-muted border-line',
    'error'  => 'bg-alert-50 text-alert border-alert-100',
];
$chipLabel = ['create' => lang('Admin.import.action.create'), 'update' => lang('Admin.import.action.update'), 'skip' => lang('Admin.import.action.skip'), 'error' => lang('Admin.import.action.error')];
$chip = static fn (string $action): string => '<span class="inline-flex items-center h-[20px] px-1.5 rounded-sm border text-[11px] font-semibold uppercase tracking-wide '
    . $chipCls[$action] . '">' . $chipLabel[$action] . '</span>';
$linkBtn = 'inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border border-line bg-white text-[13px] font-medium text-ink-500 hover:bg-canvas';
$checkCls = 'w-[15px] h-[15px] rounded-sm border-line mt-0.5';
$templateLink = '<a href="' . site_url('app/admin/import/template') . '" class="' . $linkBtn . '">' . th_icon('down', 'w-3.5 h-3.5') . lang('Admin.import.template') . '</a>';
?>
<?php if ($importStage === null): ?>
<form method="post" action="<?= site_url('app/admin/import/preview') ?>" enctype="multipart/form-data">
  <?= csrf_field() ?>
  <?= th_card(
      th_card_head(esc(lang('Admin.import.title')), $templateLink)
      . '<div class="p-4 grid lg:grid-cols-[1fr_320px] gap-5">'
      . '<div class="grid gap-4 content-start">'
      . '<div><label for="importCsv" class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.import.file') . '</label>'
      . '<input type="file" id="importCsv" name="csv" accept=".csv,text/csv" class="w-full text-[13px] text-muted file:mr-3 file:h-8 file:px-3 file:rounded-lg file:border file:border-line file:bg-white file:text-[13px] file:font-medium file:text-ink-500 file:cursor-pointer">'
      . '<p class="text-[12px] text-faint mt-1">' . esc(lang('Admin.import.fileHint', [UserImport::MAX_ROWS])) . '</p></div>'
      . '<details class="rounded-lg border border-line px-3 py-2"><summary class="cursor-pointer text-[13px] text-ink-500">' . lang('Admin.import.paste') . '</summary>'
      . '<label class="block mt-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.import.pasteLabel') . '</span>'
      . '<textarea name="csv_text" rows="6" spellcheck="false" placeholder="email,name,role&#10;alex.morgan@example.com,Alex Morgan,Requester" class="w-full px-2.5 py-2 rounded-lg border border-line bg-white font-mono text-[12px] leading-relaxed focus:border-brand"></textarea></label>'
      . '</details>'
      . '<fieldset class="grid gap-2"><legend class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.import.options') . '</legend>'
      . '<label class="flex items-start gap-2 text-[13px] text-ink-500"><input type="checkbox" name="update_existing" value="1" class="' . $checkCls . '">'
      . '<span>' . lang('Admin.import.opt.update') . ' <span class="block text-[12px] text-faint">' . lang('Admin.import.opt.updateHint') . '</span></span></label>'
      . '<label class="flex items-start gap-2 text-[13px] text-ink-500"><input type="checkbox" name="create_orgs" value="1" class="' . $checkCls . '">'
      . '<span>' . lang('Admin.import.opt.orgs') . ' <span class="block text-[12px] text-faint">' . lang('Admin.import.opt.orgsHint') . '</span></span></label>'
      . '<label class="flex items-start gap-2 text-[13px] text-ink-500"><input type="checkbox" name="send_invites" value="1" ' . ($importMailOn ? 'checked' : 'disabled') . ' class="' . $checkCls . '">'
      . '<span>' . lang('Admin.import.opt.invite') . ' <span class="block text-[12px] text-faint">'
      . ($importMailOn
          ? lang('Admin.import.opt.inviteHint')
          : lang('Admin.import.opt.inviteOff'))
      . '</span></span></label>'
      . '</fieldset>'
      . '</div>'
      . '<div class="rounded-lg bg-canvas border border-line p-3 text-[12px] text-muted leading-relaxed self-start">'
      . '<div class="font-semibold text-ink-500 mb-1">' . lang('Admin.import.columns') . '</div>'
      . '<code class="font-mono text-[12px] break-all">' . esc(implode(',', UserImport::FIELDS)) . '</code>'
      . '<ul class="mt-2 grid gap-1 list-disc pl-4">'
      . '<li>' . lang('Admin.import.help.email', ['<code class="font-mono">email</code>', '<code class="font-mono">name</code>']) . '</li>'
      . '<li>' . esc(lang('Admin.import.help.role')) . '</li>'
      . '<li>' . esc(lang('Admin.import.help.org')) . '</li>'
      . '<li>' . lang('Admin.import.help.other') . '</li>'
      . '</ul>'
      . '<p class="mt-2">' . lang('Admin.import.help.nothingSaved') . '</p>'
      . '</div>'
      . '</div>'
      . '<div class="flex items-center gap-2 px-4 py-3.5 border-t border-line bg-canvas rounded-b-xl">'
      . '<span class="text-[12px] text-muted">' . lang('Admin.import.step1') . '</span><div class="flex-1"></div>'
      . th_btn(esc(lang('Admin.import.preview')), 'type="submit"', 'brand', 'right', 'md')
      . '</div>'
  ) ?>
</form>
<?php else:
    $plan    = $importStage['plan'];
    $counts  = $plan['counts'];
    $total   = array_sum($counts);
    $todo    = $counts['create'] + $counts['update'];
    $limit   = 500;
    $visible = $importShow === 'all' ? $plan['rows'] : array_values(array_filter($plan['rows'], static fn ($p) => $p['action'] === $importShow));
    $shown   = array_slice($visible, 0, $limit);
    $opt     = $importStage['options'];
    $filter  = static function (string $key, string $label, int $n) use ($importShow): string {
        $on = $importShow === $key;

        return '<a href="' . site_url('app/admin/import') . ($key === 'all' ? '' : '?show=' . $key) . '"'
            . ($on ? ' aria-current="true"' : '')
            . ' class="inline-flex items-center gap-1.5 h-7 px-2.5 rounded-lg border text-[12px] font-medium '
            . ($on ? 'bg-emphasis text-on-emphasis border-emphasis' : 'bg-white text-ink-500 border-line hover:bg-canvas') . '">'
            . esc($label) . ' <span class="font-mono">' . number_format($n) . '</span></a>';
    };
?>
<?= th_card(
    th_card_head(esc(lang('Admin.import.previewOf', [$importStage['filename']])), '<span class="text-muted">' . lang('Admin.import.step2') . '</span>')
    . '<div class="px-4 py-3 border-b border-line grid gap-2 text-[13px] text-ink-500">'
    . '<div class="flex flex-wrap items-center gap-1.5">'
    . $filter('all', lang('Admin.import.filter.all'), $total)
    . $filter('create', lang('Admin.import.action.create'), $counts['create'])
    . $filter('update', lang('Admin.import.action.update'), $counts['update'])
    . $filter('skip', lang('Admin.import.action.skip'), $counts['skip'])
    . $filter('error', lang('Admin.import.filter.errors'), $counts['error'])
    . '</div>'
    . '<div class="text-[12px] text-muted">'
    . lang('Admin.import.summary.update', ['<span class="font-medium text-ink-500">' . ($opt['update_existing'] ? lang('Admin.import.summary.on') : lang('Admin.import.summary.off')) . '</span>']) . ' · '
    . lang('Admin.import.summary.orgs', ['<span class="font-medium text-ink-500">' . ($opt['create_orgs'] ? lang('Admin.import.summary.on') : lang('Admin.import.summary.off')) . '</span>']) . ' · '
    . lang('Admin.import.summary.invite', ['<span class="font-medium text-ink-500">' . ($opt['send_invites'] ? ($importMailOn ? lang('Admin.import.summary.on') : lang('Admin.import.summary.onNoMail')) : lang('Admin.import.summary.off')) . '</span>'])
    . ' · ' . lang('Admin.import.summary.columns', ['<span class="font-mono text-[12px]">' . esc(implode(', ', $importStage['columns'])) . '</span>'])
    . '</div>'
    . ($importStage['ignored']
        ? '<div class="text-[12px] text-muted">' . lang('Admin.import.summary.ignored', ['<span class="font-mono text-[12px]">' . esc(implode(', ', $importStage['ignored'])) . '</span>']) . '</div>'
        : '')
    . ($plan['new_orgs']
        ? '<div class="text-[12px] text-muted">' . lang('Admin.import.summary.newOrgs', [count($plan['new_orgs']), '<span class="text-ink-500">' . esc(implode(', ', array_slice($plan['new_orgs'], 0, 30))) . (count($plan['new_orgs']) > 30 ? ', …' : '') . '</span>']) . '</div>'
        : '')
    . '</div>'
    . th_table(th_table_head([[lang('Admin.import.col.row'), 'w-[56px]'], [lang('Common.label.email'), 'w-[240px]'], [lang('Common.label.name'), 'w-[180px]'], [lang('Admin.import.col.action'), 'w-[80px]'], [lang('Admin.import.col.details'), 'flex-1']]),
        $shown === [] ? '' : '<div class="max-h-[560px] overflow-y-auto">' . implode('', array_map(static function ($p) use ($chip) {
            return '<div role="row" class="flex flex-wrap md:flex-nowrap items-start gap-x-3 gap-y-1 px-4 py-2 border-b border-line last:border-0 text-[13px]">'
                . '<span role="cell" class="w-[56px] font-mono text-[12px] text-faint pt-0.5">' . (int) $p['row'] . '</span>'
                . '<span role="cell" class="w-[240px] font-mono text-[12px] text-ink truncate pt-0.5" title="' . esc($p['email'], 'attr') . '">' . ($p['email'] !== '' ? esc($p['email']) : '<span class="text-faint">' . lang('Admin.import.blank') . '</span>') . '</span>'
                . '<span role="cell" class="w-[180px] text-ink-500 truncate">' . esc($p['name']) . '</span>'
                . '<span role="cell" class="w-[80px]">' . $chip($p['action']) . '</span>'
                . '<span role="cell" class="flex-1 min-w-0 text-[12px] ' . ($p['action'] === 'error' ? 'text-alert' : 'text-muted') . ' pt-0.5">' . esc($p['reason']) . '</span>'
                . '</div>';
        }, $shown)) . '</div>',
        lang('Admin.import.col.details'),
        '<div class="px-4 py-8 text-center text-[13px] text-muted">' . lang('Admin.import.noRows') . '</div>')
    . (count($visible) > $limit
        ? '<div class="px-4 py-2 border-t border-line text-[12px] text-muted">' . esc(lang('Admin.import.truncated', [$limit, count($visible)])) . '</div>'
        : '')
    . '<div class="flex flex-wrap items-center gap-2 px-4 py-3.5 border-t border-line bg-canvas rounded-b-xl">'
    . '<span class="text-[12px] text-muted">'
    . ($todo
        ? esc(lang($counts['error'] ? 'Admin.import.todoErrors' : 'Admin.import.todo', [$counts['create'], $counts['update']]))
        : lang('Admin.import.nothing'))
    . '</span><div class="flex-1"></div>'
    . '<form method="post" action="' . site_url('app/admin/import/cancel') . '">' . csrf_field() . th_btn(esc(lang('Admin.import.startOver')), 'type="submit"', 'ghost', 'x', 'md') . '</form>'
    . ($todo
        ? '<form method="post" action="' . site_url('app/admin/import/run') . '">' . csrf_field()
            . th_btn(esc(lang('Admin.import.run', [$todo])), 'type="submit"', 'brand', 'check', 'md') . '</form>'
        : '')
    . '</div>'
) ?>
<?php endif ?>
