<?php
/**
 * Admin → Ticket setup → Categories.
 *
 * @var list<array{id:int,name:string,position:int,active:bool}> $catRows
 * @var bool $catReady @var string $catDefault
 * @var array<string,int> $catTickets @var array<string,int> $catRoutes @var array<string,int> $catTemplates
 * @var string $inputCls
 */
$badge = static fn (string $text, string $tone) => '<span class="inline-flex items-center h-[20px] px-1.5 rounded-sm border text-[11px] font-medium ' . $tone . '">' . esc($text) . '</span>';
$postBtn = static fn (string $action, string $label, string $attrs, string $kind = 'ghost', string $icon = '', string $confirm = '') =>
    '<form method="post" action="' . $action . '" class="inline"' . $confirm . '>' . csrf_field() . th_btn($label, 'type="submit" ' . $attrs, $kind, $icon) . '</form>';
$activeCount = count(array_filter($catRows, static fn ($r) => $r['active']));
$last        = count($catRows) - 1;
?>
<?php if (! $catReady): ?>
<?= th_card('<div class="p-4 text-[13px] text-muted">' . lang('Admin.categories.migrate', ['<code class="font-mono">php spark migrate</code>']) . '</div>') ?>
<?php else: ?>
<?= th_card(
    th_card_head(esc(lang('Admin.categories.label')), th_btn(esc(lang('Admin.categories.new')), 'data-modal="addCategory"', 'brand', 'plus'))
    . '<div class="px-4 py-2.5 bg-canvas border-b border-line text-[12px] text-muted">'
    . lang('Admin.categories.introActive') . ' '
    . lang('Admin.categories.introFixed')
    . '</div>'
    . th_table(th_table_head([[lang('Admin.categories.col.order'), 'w-[70px]'], [lang('Admin.categories.col.category'), 'flex-1'], [lang('Admin.categories.col.tickets'), 'w-[70px] text-right'], [lang('Admin.categories.col.routing'), 'w-[70px] text-right'], ['', 'w-[180px]'], [lang('Admin.categories.col.on'), 'w-[36px] text-right']]),
        implode('', array_map(static function (array $r, int $i) use ($catDefault, $catTickets, $catRoutes, $catTemplates, $badge, $postBtn, $activeCount, $last) {
            $key       = mb_strtolower($r['name']);
            $tickets   = $catTickets[$key] ?? 0;
            $routes    = $catRoutes[$key] ?? 0;
            $templates = $catTemplates[$key] ?? 0;
            $base      = site_url('app/admin/categories/' . $r['id']);
            $nameAttr  = esc($r['name'], 'attr');
            $isDefault = $r['name'] === $catDefault;
            $spacer    = '<span class="inline-block w-8 h-8"></span>';
            $move      = static fn (string $dir, string $glyph) => '<form method="post" action="' . $base . '/move" class="inline">' . csrf_field()
                . '<input type="hidden" name="dir" value="' . $dir . '">'
                . th_btn($glyph, 'type="submit" aria-label="' . esc(lang('Admin.categories.move.' . $dir . 'Named', [$r['name']]), 'attr') . '" title="' . esc(lang('Admin.categories.move.' . $dir), 'attr') . '"', 'ghost') . '</form>';
            $lastActive = $r['active'] && $activeCount <= 1;

            return '<div role="row" class="flex flex-wrap md:flex-nowrap items-center gap-3 px-4 py-2.5 border-b border-line last:border-0">'
                . '<span role="cell" class="w-[70px] inline-flex items-center gap-1">' . ($i > 0 ? $move('up', '↑') : $spacer) . ($i < $last ? $move('down', '↓') : $spacer) . '</span>'
                . '<span role="cell" class="flex-1 basis-[calc(100%-82px)] md:basis-0 min-w-0 flex flex-wrap items-center gap-x-2 gap-y-1 text-[13px] ' . ($r['active'] ? 'text-ink font-medium' : 'text-muted') . '">'
                . '<span class="truncate">' . esc($r['name']) . '</span>'
                . ($isDefault ? $badge(lang('Admin.categories.default'), 'bg-brand-50 text-brand border-brand-100') : '')
                . ($r['active'] ? '' : $badge(lang('Admin.categories.inactive'), 'bg-chip text-muted border-line'))
                . ($templates ? '<span class="text-[12px] text-faint">' . esc(lang('Admin.categories.templates', [$templates])) . '</span>' : '')
                // Below md the counts show here instead; screen readers get them from their own cells.
                . '<span class="md:hidden basis-full text-[12px] font-normal text-faint" aria-hidden="true">'
                . esc(lang('Admin.categories.col.tickets')) . ' ' . $tickets . ' · ' . esc(lang('Admin.categories.col.routing')) . ' ' . $routes . '</span>'
                . '</span>'
                . '<span role="cell" class="max-md:sr-only md:inline w-[70px] text-right font-mono text-[12px] text-muted">' . $tickets . '</span>'
                . '<span role="cell" class="max-md:sr-only md:inline w-[70px] text-right font-mono text-[12px] text-muted">' . $routes . '</span>'
                . '<span role="cell" class="md:w-[180px] flex items-center justify-end gap-1">'
                . (($r['active'] && ! $isDefault) ? $postBtn($base . '/default', esc(lang('Admin.categories.default')), 'aria-label="' . esc(lang('Admin.categories.makeDefault', [$r['name']]), 'attr') . '" title="' . esc(lang('Admin.categories.makeDefaultTitle'), 'attr') . '"') : '')
                . th_btn(esc(lang('Admin.categories.rename')), 'data-modal="renameCategory-' . $r['id'] . '" aria-label="' . esc(lang('Admin.categories.renameNamed', [$r['name']]), 'attr') . '"', 'ghost', 'edit')
                . (($tickets === 0 && $routes === 0 && $templates === 0 && ! $lastActive)
                    ? $postBtn($base . '/delete', '', 'aria-label="' . esc(lang('Admin.categories.deleteNamed', [$r['name']]), 'attr') . '" title="' . esc(lang('Admin.categories.delete'), 'attr') . '"', 'danger', 'trash',
                        ' data-confirm="' . esc(lang('Admin.categories.deleteConfirm', [$r['name']]), 'attr') . '" data-confirm-label="' . esc(lang('Admin.categories.delete'), 'attr') . '" data-confirm-title="' . esc(lang('Admin.categories.deleteTitle'), 'attr') . '"')
                    : '')
                . '</span>'
                . '<span role="cell" class="w-[36px] flex justify-end max-md:ml-auto">'
                . th_toggle($r['active'], $base . '/toggle', lang('Admin.categories.activeNamed', [$r['name']]),
                    $tickets ? lang('Admin.categories.deactivateConfirm', [$r['name'], $tickets]) : '',
                    $lastActive, lang('Admin.categories.lastActive'))
                . '</span>'
                . '</div>';
        }, $catRows, array_keys($catRows))), lang('Admin.categories.label'), th_empty('tag', lang('Admin.categories.emptyTitle'), lang('Admin.categories.emptyBody')))
) ?>

<template id="tpl-addCategory">
  <form method="post" action="<?= site_url('app/admin/categories') ?>" data-modal-title="<?= esc(lang('Admin.categories.new'), 'attr') ?>" data-submit="<?= esc(lang('Admin.categories.add'), 'attr') ?>">
    <?= csrf_field() ?>
    <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Common.label.name') ?><span class="text-alert"> *</span></span>
      <input name="name" required maxlength="<?= \App\Libraries\Categories::MAX_LENGTH ?>" placeholder="<?= esc(lang('Admin.categories.namePlaceholder'), 'attr') ?>" class="<?= $inputCls ?>"></label>
    <p class="text-[12px] text-faint mt-1"><?= esc(lang('Admin.categories.nameHint')) ?></p>
  </form>
</template>

<?php foreach ($catRows as $r): ?>
<template id="tpl-renameCategory-<?= $r['id'] ?>">
  <form method="post" action="<?= site_url('app/admin/categories/' . $r['id'] . '/rename') ?>" data-modal-title="<?= esc(lang('Admin.categories.renameNamed', [$r['name']]), 'attr') ?>" data-modal-sub="<?= esc(lang('Admin.categories.renameSub'), 'attr') ?>" data-submit="<?= esc(lang('Admin.categories.rename'), 'attr') ?>">
    <?= csrf_field() ?>
    <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.categories.newName') ?><span class="text-alert"> *</span></span>
      <input name="name" required maxlength="<?= \App\Libraries\Categories::MAX_LENGTH ?>" value="<?= esc($r['name'], 'attr') ?>" class="<?= $inputCls ?>"></label>
  </form>
</template>
<?php endforeach ?>
<?php endif ?>
