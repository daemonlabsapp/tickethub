<?php
/**
 * Link-incidents dialog for a problem. Multi-select, because a problem is
 * usually raised once a cluster of incidents already exists.
 */
helper('i18n');
$rows = '';
foreach ($results as $r) {
    $t   = $r['t'];
    $req = $users[(int) $t['requester_id']] ?? null;
    $why = $r['why'] ? implode(' · ', array_map('esc', $r['why'])) : esc(lang('Problems.link.recentOpen'));
    $strength = $r['score'] >= 55 ? [lang('Common.match.strong'), 'bg-brand-50 text-brand border-brand-100']
        : ($r['score'] >= 32 ? [lang('Common.match.likely'), 'bg-signal-50 text-signal-text border-signal-100']
        : [lang('Common.match.possible'), 'bg-canvas text-muted border-line']);

    $rows .= '<label class="flex items-start gap-3 p-3 rounded-lg border border-line hover:border-[#CBD1DC] hover:bg-canvas cursor-pointer transition has-checked:border-brand has-checked:bg-brand-50">'
        . '<input type="checkbox" name="codes[]" value="' . esc($t['code'], 'attr') . '" class="mt-1 w-[15px] h-[15px] rounded-sm border-line shrink-0">'
        . '<span class="min-w-0 flex-1">'
        . '<span class="flex flex-wrap items-center gap-2">'
        . '<span class="font-mono text-[11px] text-faint">' . esc($t['code']) . '</span>'
        . th_status_chip($t['status'])
        . '<span class="inline-flex items-center h-[18px] px-1.5 rounded-sm border text-[11px] font-bold uppercase tracking-wide ' . $strength[1] . '">' . esc($strength[0]) . '</span>'
        . '</span>'
        . '<span class="block text-[14px] font-medium text-ink mt-1 truncate">' . esc($t['subject']) . '</span>'
        . '<span class="block text-[12px] text-faint mt-1">'
        . esc(lang('Problems.link.meta', ['requester' => $req['name'] ?? '—', 'category' => $t['category'], 'when' => th_rel($t['updated_at'])]))
        . ' <span class="text-muted">— ' . $why . '</span></span>'
        . '</span></label>';
}

if (! $rows) {
    $rows = '<div class="py-8 text-center"><p class="text-[13px] text-muted">'
        . ($q !== ''
            ? esc(lang('Problems.link.noMatch', [$q]))
            : esc(lang('Problems.link.noSuggestions')))
        . '</p></div>';
}

if (! empty($listOnly)) {
    echo $rows;

    return;
}
?>
<form method="post" action="<?= site_url('app/problems/' . $p['id'] . '/link') ?>"
      data-modal-title="<?= esc(lang('Problems.link.title', [$p['code']]), 'attr') ?>"
      data-modal-sub="<?= esc(mb_substr($p['title'], 0, 90), 'attr') ?>"
      data-modal-width="max-w-2xl" data-submit="<?= esc(lang('Problems.link.submit'), 'attr') ?>">
  <?= csrf_field() ?>

  <div class="relative mb-3">
    <span class="absolute left-2.5 top-1/2 -translate-y-1/2 text-faint"><?= th_icon('search', 'w-4 h-4') ?></span>
    <input type="search" value="<?= esc($q, 'attr') ?>" autocomplete="off" aria-label="<?= esc(lang('Problems.link.searchLabel'), 'attr') ?>"
           data-live-search="<?= site_url('app/problems/' . $p['id'] . '/link-search') ?>"
           placeholder="<?= esc(lang('Problems.link.placeholder'), 'attr') ?>"
           class="w-full h-9 pl-8 pr-3 rounded-lg border border-line bg-white text-[13px] placeholder:text-faint focus:border-brand">
  </div>

  <p data-live-caption class="text-[12px] text-faint mb-2"
     data-suggest="<?= esc(lang('Problems.link.suggested'), 'attr') ?>"
     data-search="<?= esc(lang('Problems.link.results'), 'attr') ?>">
    <?= esc(lang($q !== '' ? 'Problems.link.results' : 'Problems.link.suggested')) ?>
  </p>

  <div data-live-results class="space-y-2 max-h-[380px] overflow-y-auto -mx-1 px-1"><?= $rows ?></div>

  <p class="text-[12px] text-faint mt-3"><?= lang('Problems.link.hint') ?></p>
</form>
