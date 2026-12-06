<?php
/**
 * Shared catalog grid + per-item request modal templates.
 * Expects: $items, $cat (active category), $baseUrl (page url), $requestUrlFn (fn id => url),
 *          $onBehalf (bool), $requesters (when $onBehalf)
 * Requester-facing strings come from Portal.catalog; the admin item editor ($editable) is agent-only.
 */
helper('i18n');
// 'All' is the controllers' sentinel for "no category filter"; only its label is translated.
$cats = array_merge(['All'],array_values(array_unique(array_column($items, 'category'))));
$list = array_values(array_filter($items, static fn ($c) => $cat === 'All' || $c['category'] === $cat));
?>
<div class="flex flex-wrap gap-1.5 mb-4">
  <?php foreach ($cats as $c): $on = $cat === $c; ?>
  <a href="<?= $baseUrl . ($c === 'All' ? '' : '?cat=' . urlencode($c)) ?>"<?= $on ? ' aria-current="page"' : '' ?> class="h-8 px-3 rounded-lg text-[13px] font-medium border transition inline-flex items-center
    <?= $on ? 'bg-emphasis text-on-emphasis border-emphasis' : 'bg-white text-muted border-line hover:text-ink' ?>"><?= esc($c === 'All' ? lang('Portal.catalog.all') : $c) ?></a>
  <?php endforeach ?>
</div>
<?php
$editable = $editable ?? false;
// A stored field entry is only rendered when it has the bits the form needs;
// anything malformed (hand-typed JSON from before validation) is skipped, not fatal.
$safeFields = static function (?string $json): array {
    $fields = json_decode((string) $json, true);
    if (! is_array($fields)) {
        return [];
    }
    $out = [];
    foreach ($fields as $f) {
        if (! is_array($f) || ! isset($f['k'], $f['label']) || ! is_scalar($f['k']) || ! is_scalar($f['label']) || trim((string) $f['k']) === '') {
            continue;
        }
        $type = isset($f['type']) && is_scalar($f['type']) ? strtolower((string) $f['type']) : 'text';
        $opts = $f['options'] ?? $f['opts'] ?? [];
        $out[] = [
            'k' => (string) $f['k'], 'label' => (string) $f['label'],
            'type' => in_array($type, ['text', 'select', 'textarea', 'date', 'number'], true) ? $type : 'text',
            'options' => is_array($opts) ? array_values(array_filter($opts, 'is_scalar')) : [],
            'required' => filter_var($f['required'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    return $out;
};
?>
<?php if (! $list): ?>
  <?= th_card(th_empty('layers', lang($items ? 'Portal.catalog.emptyCatTitle' : 'Portal.catalog.emptyTitle'), $items ? lang('Portal.catalog.emptyCatBody') : ($editable ? lang('Catalog.emptyEditable') : lang('Portal.catalog.emptyBody')),$editable && ! $items ? th_btn(esc(lang('Catalog.addItem')), 'data-modal="addCatalog"', 'brand', 'plus') : '')) ?>
<?php endif ?>
<div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-3">
  <?php foreach ($list as $c): ?>
  <?php // The edit control sits beside the card button, not inside it, so it is reachable by keyboard. ?>
  <div class="relative">
  <button type="button" data-modal="catalog-<?= $c['id'] ?>" class="w-full h-full text-left bg-white border border-line rounded-xl shadow-card p-4 hover:border-brand-100 hover:shadow-pop transition group">
    <div class="w-9 h-9 rounded-lg bg-brand-50 border border-brand-100 grid place-items-center text-brand mb-3"><?= th_icon($c['icon'], 'w-[18px] h-[18px]') ?></div>
    <h3 class="font-display text-[16px] font-semibold text-ink"><?= esc($c['name']) ?></h3>
    <p class="text-[13px] text-muted mt-1 leading-relaxed"><?= esc($c['description']) ?></p>
    <div class="flex items-center gap-2 mt-3 pt-3 border-t border-line text-[12px]">
      <span class="font-mono text-faint"><?= esc($c['sla']) ?></span>
      <?php if ($c['approval'] !== 'None'): ?><span class="inline-flex items-center gap-1 text-signal-text"><?= th_icon('shield', 'w-3 h-3') ?><?= esc(lang('Portal.catalog.approval', [$c['approval']])) ?></span><?php endif ?>
      <span class="ml-auto text-brand font-semibold group-hover:underline"><?= lang($onBehalf ? 'Portal.catalog.raise' : 'Portal.catalog.request') ?></span>
    </div>
  </button>
  <?php if ($editable): ?>
  <button type="button" data-modal="editCatalog-<?= $c['id'] ?>" class="absolute top-3 right-3 w-8 h-8 grid place-items-center rounded-md text-faint hover:text-ink hover:bg-canvas" title="<?= esc(lang('Catalog.editItem'), 'attr') ?>" aria-label="<?= esc(lang('Catalog.editNamed', [$c['name']]), 'attr') ?>"><?= th_icon('edit', 'w-3.5 h-3.5') ?></button>
  <?php endif ?>
  </div>
  <?php endforeach ?>
</div>

<?php foreach ($items as $c): $fields = $safeFields($c['fields'] ?? '[]'); ?>
<template id="tpl-catalog-<?= $c['id'] ?>">
  <form method="post" action="<?= $requestUrlFn((int) $c['id']) ?>" data-modal-title="<?= esc($c['name'], 'attr') ?>"
        data-modal-sub="<?= esc($c['sla'] . ' · ' . ($c['approval'] === 'None' ? lang('Portal.catalog.approvalNone') : lang('Portal.catalog.approvalReq', [$c['approval']])), 'attr') ?>"
        data-modal-width="max-w-xl" data-submit="<?= esc(lang('Portal.catalog.submit'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <?php if ($onBehalf): ?>
      <div class="sm:col-span-2"><label for="cat-<?= $c['id'] ?>-requester" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Portal.catalog.requestingFor') ?></label>
        <select id="cat-<?= $c['id'] ?>-requester" name="requester_id" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <?php foreach ($requesters as $u): ?><option value="<?= $u['id'] ?>"><?= esc($u['name']) ?> — <?= esc($u['dept']) ?></option><?php endforeach ?>
        </select></div>
      <?php endif ?>
      <?php foreach ($fields as $fi => $f): $half = $f['type'] !== 'textarea'; $req = $f['required'] ? ' required' : ''; $fid = 'cat-' . $c['id'] . '-f' . $fi; $req .= ' id="' . $fid . '"'; ?>
      <div class="<?= $half ? '' : 'sm:col-span-2' ?>">
        <label for="<?= $fid ?>" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= esc($f['label']) ?><?= $f['required'] ? '<span class="text-alert"> *</span>' : '' ?></label>
        <?php if ($f['type'] === 'select'): ?>
        <select name="<?= esc($f['k'], 'attr') ?>"<?= $req ?> class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <?php if (! $f['required']): ?><option value="">—</option><?php endif ?>
          <?php foreach ($f['options'] as $o): ?><option><?= esc($o) ?></option><?php endforeach ?>
        </select>
        <?php elseif ($f['type'] === 'textarea'): ?>
        <textarea name="<?= esc($f['k'], 'attr') ?>" rows="3"<?= $req ?> class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] leading-relaxed focus:border-brand"></textarea>
        <?php else: ?>
        <input name="<?= esc($f['k'], 'attr') ?>" type="<?= in_array($f['type'], ['date', 'number'], true) ? $f['type'] : 'text' ?>"<?= $req ?> class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand">
        <?php endif ?>
      </div>
      <?php endforeach ?>
      <div class="sm:col-span-2"><label for="cat-<?= $c['id'] ?>-notes" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Portal.catalog.notes') ?></label>
        <textarea id="cat-<?= $c['id'] ?>-notes" name="notes" rows="3" placeholder="<?= esc(lang('Portal.catalog.optional'), 'attr') ?>" class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] leading-relaxed placeholder:text-faint focus:border-brand"></textarea></div>
    </div>
  </form>
</template>
<?php endforeach ?>

<?php if ($editable):
  $itemFields = static function (array $c = []) use ($groups) {
      $p = 'ci-' . ($c['id'] ?? 'new') . '-';
      $icons = ['laptop', 'layers', 'lock', 'users', 'logout', 'phone', 'monitor', 'zap', 'mail', 'server', 'book', 'shield'];
      $html = '<div class="grid sm:grid-cols-2 gap-3.5">'
          . '<div class="sm:col-span-2"><label for="' . $p . 'name" class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Catalog.field.name')) . '<span class="text-alert"> *</span></label>'
          . '<input id="' . $p . 'name" name="name" required value="' . esc($c['name'] ?? '', 'attr') . '" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>'
          . '<div><label for="' . $p . 'category" class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Catalog.field.category')) . '</label>'
          . '<input id="' . $p . 'category" name="category" value="' . esc($c['category'] ?? 'Hardware', 'attr') . '" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>'
          . '<div><label for="' . $p . 'icon" class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Catalog.field.icon')) . '</label>'
          . '<select id="' . $p . 'icon" name="icon" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">';
      foreach ($icons as $ic) {
          $html .= '<option' . (($c['icon'] ?? 'layers') === $ic ? ' selected' : '') . '>' . $ic . '</option>';
      }
      $html .= '</select></div>'
          . '<div class="sm:col-span-2"><label for="' . $p . 'description" class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Catalog.field.description')) . '</label>'
          . '<input id="' . $p . 'description" name="description" value="' . esc($c['description'] ?? '', 'attr') . '" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>'
          . '<div><label for="' . $p . 'sla" class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Catalog.field.sla')) . '</label>'
          . '<input id="' . $p . 'sla" name="sla" value="' . esc($c['sla'] ?? '3 business days', 'attr') . '" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>'
          . '<div><label for="' . $p . 'approval" class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Catalog.field.approval')) . '</label>'
          . '<input id="' . $p . 'approval" name="approval" value="' . esc($c['approval'] ?? 'None', 'attr') . '" placeholder="' . esc(lang('Catalog.field.approvalPlaceholder'), 'attr') . '" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>'
          . '<div class="sm:col-span-2"><label for="' . $p . 'group_id" class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Catalog.field.group')) . '</label>'
          . '<select id="' . $p . 'group_id" name="group_id" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">'
          . '<option value="">' . esc(lang('Catalog.field.groupAuto')) . '</option>'
          . implode('', array_map(static fn ($g) => '<option value="' . $g['id'] . '"' . ((int) ($c['group_id'] ?? 0) === (int) $g['id'] ? ' selected' : '') . '>' . esc($g['name']) . '</option>', $groups))
          . '</select></div>'
          . '<div class="sm:col-span-2"><label for="' . $p . 'fields" class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Catalog.field.fields')) . '</label>'
          . '<textarea id="' . $p . 'fields" name="fields" rows="5" class="w-full px-2.5 py-2 rounded-lg border border-line text-[12px] font-mono leading-relaxed focus:border-brand">'
          . esc($c ? json_encode(json_decode($c['fields'] ?? '[]', true) ?: [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) : '[]')
          . '</textarea>'
          . '<p class="text-[12px] text-faint mt-1">' . lang('Catalog.field.fieldsHint', ['shape' => '<code class="font-mono">{"k":"slug","label":"…","type":"text|select|textarea|date|number","required":false,"options":[…]}</code>', 'options' => '<code class="font-mono">options</code>', 'empty' => '<code class="font-mono">[]</code>']) . '</p></div>'
          . '</div>';

      return $html;
  };
?>
<template id="tpl-addCatalog">
  <form method="post" action="<?= site_url('app/catalog') ?>" data-modal-title="<?= esc(lang('Catalog.add.title'), 'attr') ?>" data-modal-width="max-w-xl" data-submit="<?= esc(lang('Catalog.add.submit'), 'attr') ?>">
    <?= csrf_field() ?>
    <?= $itemFields() ?>
  </form>
</template>
<?php foreach ($items as $c): ?>
<template id="tpl-editCatalog-<?= $c['id'] ?>">
  <div data-modal-title="<?= esc(lang('Catalog.editNamed', [$c['name']]), 'attr') ?>" data-modal-width="max-w-xl" data-submit="<?= esc(lang('Catalog.edit.submit'), 'attr') ?>">
    <form method="post" action="<?= site_url('app/catalog/' . $c['id'] . '/update') ?>" data-primary>
      <?= csrf_field() ?>
      <?= $itemFields($c) ?>
    </form>
    <form method="post" action="<?= site_url('app/catalog/' . $c['id'] . '/delete') ?>" data-confirm="<?= esc(lang('Catalog.edit.deleteConfirm', [$c['name']]), 'attr') ?>" data-confirm-label="<?= esc(lang('Common.btn.delete'), 'attr') ?>" class="mt-3">
      <?= csrf_field() ?>
      <button type="submit" class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border border-alert-100 bg-white text-[13px] font-medium text-alert hover:bg-alert-50"><?= th_icon('trash', 'w-3.5 h-3.5') ?><?= lang('Catalog.edit.delete') ?></button>
    </form>
  </div>
</template>
<?php endforeach ?>
<?php endif ?>
