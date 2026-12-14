<?= $this->extend('layouts/agent') ?>
<?= $this->section('content') ?>

<?php
helper('i18n');
$viewLabels = [];
foreach (['all', 'mine', 'group', 'unassigned', 'overdue', 'escalated', 'closed', 'every'] as $v) {
    $viewLabels[$v] = esc(lang('Tickets.view.' . $v));
}
$f = $filters;
// The list URL with one filter dropped. Keys go in the same order the saved-view
// form stores them, so a chip link can still light up a matching saved view.
$filterKeys = ['q', 'status', 'priority', 'type', 'category', 'source', 'group', 'agent', 'org', 'sort'];
$urlWithout = static function (array $drop) use ($f, $view, $filterKeys): string {
    $params = ['view' => $view];
    foreach ($filterKeys as $k) {
        if (! in_array($k, $drop, true) && (string) ($f[$k] ?? '') !== '') {
            $params[$k] = $f[$k];
        }
    }

    return site_url('app/tickets') . '?' . http_build_query($params);
};
$agentPool  = $isAdmin ? $agents : $assignableAgents;
$groupNames = array_column($groups, 'name', 'id');
$agentNames = array_column($agentPool, 'name', 'id');
$orgNames   = array_column($orgs ?? [], 'name', 'id');

// Active-filter chips, each removable on its own.
$chipLabels = ['q' => lang('Tickets.field.search'), 'status' => lang('Tickets.field.status'), 'priority' => lang('Tickets.field.priority'),
    'type' => lang('Tickets.field.type'), 'category' => lang('Tickets.field.category'), 'source' => lang('Tickets.field.source'),
    'group' => lang('Tickets.field.group'), 'agent' => lang('Tickets.field.assignee'), 'org' => lang('Tickets.field.organization')];
$chips = [];
foreach ($chipLabels as $k => $label) {
    $v = (string) ($f[$k] ?? '');
    if ($v === '') {
        continue;
    }
    $chips[$k] = [$label, match ($k) {
        'q'        => lang('Tickets.filter.quoted', [$v]),
        'status'   => th_t('Common.status.' . $v, $v),
        'priority' => th_t('Common.priority.' . $v, $v),
        'type'     => th_t('Common.type.' . $v, $v),
        'group'    => $groupNames[$v] ?? $v,
        'agent'    => $v === 'none' ? lang('Tickets.unassigned') : ($agentNames[$v] ?? ($users[(int) $v]['name'] ?? $v)),
        'org'      => $orgNames[$v] ?? $v,
        default    => $v,
    }];
}
// Display names for the fixed vocabularies; option values stay the stored English.
$statusOpts   = array_map(static fn ($s) => [$s, th_t('Common.status.' . $s, $s)], array_keys(TH_STATUS));
$priorityOpts = array_map(static fn ($s) => [$s, th_t('Common.priority.' . $s, $s)], array_keys(TH_PRIORITY));
$moreKeys    = ['priority', 'type', 'category', 'source', 'org'];
$moreActive  = count(array_filter($moreKeys, static fn ($k) => (string) ($f[$k] ?? '') !== ''));
$filterCount = count(array_diff_key($chips, ['q' => 1]));
$btnGhost    = 'inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border border-line bg-white text-[13px] font-medium text-ink-500 hover:bg-canvas';
?>
<div class="p-5 max-w-[1400px] mx-auto fade-in">
  <div class="flex flex-wrap items-end justify-between gap-3 mb-5">
    <div>
      <h1 class="font-display text-[24px] font-semibold text-ink"><?= esc(lang('Tickets.list.title')) ?></h1>
      <p class="text-[13px] text-muted mt-1"><?= esc(lang('Tickets.list.intro')) ?></p>
    </div>
    <div class="flex items-center gap-2">
      <a href="<?= site_url('app/tickets/export') . '?' . http_build_query(array_filter(['view' => $view] + $f)) ?>" class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border border-line bg-white text-[13px] font-medium text-ink-500 hover:bg-canvas"><?= th_icon('ext', 'w-3.5 h-3.5') ?><?= esc(lang('Tickets.list.exportCsv')) ?></a>
      <?= th_btn(esc(lang('Tickets.list.newTicket')), 'data-modal="newTicket"', 'brand', 'plus') ?>
    </div>
  </div>

  <section class="bg-white border border-line rounded-xl shadow-card">
    <!-- saved views -->
    <div class="flex items-center gap-1 p-2 border-b border-line overflow-x-auto">
      <?php foreach ($viewLabels as $v => $label): $on = $view === $v; ?>
      <a href="<?= site_url('app/tickets') . ($v === 'all' ? '' : '?view=' . $v) ?>" class="h-8 px-2.5 rounded-lg text-[13px] font-medium whitespace-nowrap transition inline-flex items-center
        <?= $on ? 'bg-emphasis text-on-emphasis' : 'text-muted hover:bg-canvas hover:text-ink' ?>"<?= $on ? ' aria-current="page"' : '' ?>><?= $label ?>
        <span class="ml-1 font-mono text-[11px] <?= $on ? 'text-on-emphasis/70' : 'text-faint' ?>"><?= $counts[$v] ?></span></a>
      <?php endforeach ?>

      <?php // Agent-defined views sit alongside the built-ins, visually separated. ?>
      <?php if ($savedViews): ?><span class="w-px h-5 bg-line mx-1 shrink-0"></span><?php endif ?>
      <?php foreach ($savedViews as $sv): $active = ($_SERVER['QUERY_STRING'] ?? '') === $sv['query']; ?>
      <span class="group relative inline-flex items-center shrink-0">
        <a href="<?= site_url('app/tickets') . '?' . esc($sv['query'], 'attr') ?>"
           title="<?= esc($sv['shared'] ? lang('Tickets.view.sharedBy', [$sv['owner']]) : lang('Tickets.view.yours'), 'attr') ?>"
           class="h-8 pl-2.5 pr-6 rounded-lg text-[13px] font-medium whitespace-nowrap transition inline-flex items-center gap-1
                  <?= $active ? 'bg-emphasis text-on-emphasis' : 'text-muted hover:bg-canvas hover:text-ink' ?>"<?= $active ? ' aria-current="page"' : '' ?>>
          <?php if ($sv['shared']): ?><span class="text-[11px] opacity-70"><?= th_icon('users', 'w-3 h-3') ?></span><?php endif ?>
          <?= esc($sv['name']) ?></a>
        <?php if ((int) $sv['user_id'] === (int) $me['id']): ?>
        <form method="post" action="<?= site_url('app/tickets/views/' . $sv['id'] . '/delete') ?>" class="absolute right-1">
          <?= csrf_field() ?>
          <button type="submit" title="<?= esc(lang('Tickets.view.remove'), 'attr') ?>" aria-label="<?= esc(lang('Tickets.view.removeNamed', [$sv['name']]), 'attr') ?>" class="w-4 h-4 grid place-items-center rounded-sm <?= $active ? 'text-on-emphasis/70' : 'text-faint' ?> opacity-0 group-hover:opacity-100 focus-visible:opacity-100 hover:text-alert transition"><?= th_icon('x', 'w-3 h-3') ?></button>
        </form>
        <?php endif ?>
      </span>
      <?php endforeach ?>

      <button type="button" data-modal="saveView" class="h-8 px-2.5 rounded-lg text-[13px] font-medium whitespace-nowrap text-muted hover:bg-canvas hover:text-ink inline-flex items-center gap-1 shrink-0 ml-auto">
        <?= th_icon('plus', 'w-3.5 h-3.5') ?><?= esc(lang('Tickets.view.save')) ?></button>
    </div>

    <!-- filters -->
    <?php // One row on desktop: search, the three filters people use most, the rest behind
          // "More filters", then sort. Below md the filters sit behind a toggle. ?>
    <form method="get" action="<?= site_url('app/tickets') ?>" class="p-3 border-b border-line">
      <input type="hidden" name="view" value="<?= esc($view, 'attr') ?>">
      <div class="flex flex-wrap lg:flex-nowrap items-center gap-2">
        <div class="relative flex-1 min-w-[180px]">
          <span class="absolute left-2.5 top-1/2 -translate-y-1/2 text-faint"><?= th_icon('search', 'w-4 h-4') ?></span>
          <input type="search" name="q" value="<?= esc($f['q'], 'attr') ?>" placeholder="<?= esc(lang('Tickets.filter.placeholder'), 'attr') ?>" aria-label="<?= esc(lang('Tickets.filter.searchLabel'), 'attr') ?>"
            class="w-full h-8 pl-8 pr-3 rounded-lg border border-line bg-white text-[13px] placeholder:text-faint">
        </div>
        <button type="button" data-filters-toggle aria-controls="ticketFilters" aria-expanded="false" class="md:hidden <?= $btnGhost ?>">
          <?= th_icon('filter', 'w-3.5 h-3.5') ?><?= esc(lang('Tickets.filter.toggle')) ?><?= $filterCount ? ' (' . $filterCount . ')' : '' ?></button>
        <div id="ticketFilters" class="hidden w-full flex-wrap items-center gap-2 md:contents">
          <?= th_select('status', $f['status'], array_merge([['', lang('Tickets.filter.anyStatus')]], $statusOpts), 'data-autosubmit', lang('Tickets.field.status')) ?>
          <?= th_select('agent', $f['agent'], array_merge([['', lang('Tickets.filter.anyAssignee')], ['none', lang('Tickets.unassigned')]], array_map(static fn ($a) => [$a['id'], $a['name']], $agentPool)), 'data-autosubmit', lang('Tickets.field.assignee')) ?>
          <?= th_select('group', $f['group'], array_merge([['', lang('Tickets.filter.anyGroup')]], array_map(static fn ($g) => [$g['id'], $g['name']], $groups)), 'data-autosubmit', lang('Tickets.field.group')) ?>
          <details data-more-filters class="relative max-md:basis-full">
            <summary class="list-none [&::-webkit-details-marker]:hidden cursor-pointer select-none <?= $moreActive ? str_replace(['border-line', 'text-ink-500'], ['border-brand-100', 'text-brand'], $btnGhost) : $btnGhost ?>">
              <?= th_icon('filter', 'w-3.5 h-3.5') ?><?= esc(lang('Tickets.filter.more')) ?><?= $moreActive ? ' (' . $moreActive . ')' : '' ?><?= th_icon('down', 'w-3.5 h-3.5') ?></summary>
            <div class="mt-2 md:mt-1 md:absolute md:left-0 md:top-full z-30 md:w-64 p-3 bg-white border border-line rounded-xl shadow-card space-y-2.5 [&_select]:w-full">
              <div><label for="tf-priority" class="block text-[12px] font-medium text-ink-500 mb-1"><?= esc(lang('Tickets.field.priority')) ?></label>
                <?= th_select('priority', $f['priority'], array_merge([['', lang('Tickets.filter.anyPriority')]], $priorityOpts), 'id="tf-priority" data-autosubmit') ?></div>
              <div><label for="tf-type" class="block text-[12px] font-medium text-ink-500 mb-1"><?= esc(lang('Tickets.field.type')) ?></label>
                <?= th_select('type', $f['type'], [['', lang('Tickets.filter.anyType')], ['Incident', th_t('Common.type.Incident', 'Incident')], ['Service request', th_t('Common.type.Service request', 'Service request')]], 'id="tf-type" data-autosubmit') ?></div>
              <div><label for="tf-category" class="block text-[12px] font-medium text-ink-500 mb-1"><?= esc(lang('Tickets.field.category')) ?></label>
                <?= th_select('category', $f['category'] ?? '', array_merge([['', lang('Tickets.filter.anyCategory')]], array_map(static fn ($c) => [$c, $c], th_categories(false))), 'id="tf-category" data-autosubmit') ?></div>
              <div><label for="tf-source" class="block text-[12px] font-medium text-ink-500 mb-1"><?= esc(lang('Tickets.field.source')) ?></label>
                <?= th_select('source', $f['source'] ?? '', array_merge([['', lang('Tickets.filter.anySource')]], array_map(static fn ($s) => [$s, $s], TH_SOURCES)), 'id="tf-source" data-autosubmit') ?></div>
              <?php // Organization: only once the organizations module's migration has run (users.org_id). ?>
              <?php if (! empty($orgs)): ?>
              <div><label for="tf-org" class="block text-[12px] font-medium text-ink-500 mb-1"><?= esc(lang('Tickets.field.organization')) ?></label>
                <?= th_select('org', $f['org'] ?? '', array_merge([['', lang('Tickets.filter.anyOrg')]], array_map(static fn ($o) => [$o['id'], $o['name']], $orgs)), 'id="tf-org" data-autosubmit') ?></div>
              <?php endif ?>
            </div>
          </details>
          <?= th_select('sort', $f['sort'], [['sla', lang('Tickets.filter.sortSla')], ['updated', lang('Tickets.filter.sortUpdated')], ['created', lang('Tickets.filter.sortCreated')], ['priority', lang('Tickets.filter.sortPriority')]], 'data-autosubmit', lang('Tickets.filter.sortLabel')) ?>
        </div>
      </div>
      <?php if ($chips): ?>
      <div class="flex flex-wrap items-center gap-1.5 mt-2.5">
        <span class="text-[12px] text-faint mr-0.5"><?= esc(lang('Tickets.filter.filteredBy')) ?></span>
        <?php foreach ($chips as $k => [$label, $shown]): ?>
        <a href="<?= esc($urlWithout([$k]), 'attr') ?>" aria-label="<?= esc(lang('Tickets.filter.removeChip', [$label . ': ' . $shown]), 'attr') ?>"
           class="inline-flex items-center gap-1 h-6 pl-2 pr-1.5 rounded-md bg-chip text-[12px] text-ink-500 hover:bg-line transition">
          <span class="text-muted"><?= esc($label) ?>:</span><span class="max-w-[200px] truncate"><?= esc($shown) ?></span><?= th_icon('x', 'w-3 h-3 text-faint') ?></a>
        <?php endforeach ?>
        <?php if (count($chips) > 1): ?>
        <a href="<?= esc($urlWithout(array_keys($chips)), 'attr') ?>" class="ml-1 text-[12px] text-brand font-medium hover:underline"><?= esc(lang('Tickets.filter.clearAll')) ?></a>
        <?php endif ?>
      </div>
      <?php endif ?>
    </form>

    <!-- bulk bar -->
    <form id="bulkForm" method="post" action="<?= site_url('app/tickets/bulk') ?>" class="hidden">
      <?= csrf_field() ?>
      <input type="hidden" id="bulkAction" name="action" value="">
      <input type="hidden" id="bulkValue" name="value" value="">
    </form>
    <?php // th-inverse: deliberately dark in both themes (bg-ink alone turned light grey in dark mode).
          // Delete is kept apart from the everyday actions, at the far end behind a divider. ?>
    <?php $bulkCtl = 'h-8 rounded-md bg-ink-600 border border-white/15 text-[12px] text-white'; ?>
    <div id="bulkBar" role="region" aria-label="<?= esc(lang('Tickets.bulk.region'), 'attr') ?>" class="th-inverse [color-scheme:dark] hidden flex-wrap items-center gap-2 px-4 py-2 min-h-12 bg-ink text-white border-b border-ink-600">
      <span id="bulkCount" class="text-[13px] font-medium" aria-live="polite"><?= esc(lang('Tickets.bulk.selected', [0])) ?></span>
      <span class="w-px h-5 bg-white/15 mx-1" aria-hidden="true"></span>
      <select data-bulk="assign" aria-label="<?= esc(lang('Tickets.bulk.assign'), 'attr') ?>" class="<?= $bulkCtl ?> pl-2">
        <option value=""><?= esc(lang('Tickets.bulk.assignTo')) ?></option>
        <?php foreach ($assignableAgents as $a): ?><option value="<?= $a['id'] ?>"><?= esc($a['name']) ?></option><?php endforeach ?>
      </select>
      <select data-bulk="group" aria-label="<?= esc(lang('Tickets.bulk.group'), 'attr') ?>" class="<?= $bulkCtl ?> pl-2">
        <option value=""><?= esc(lang('Tickets.bulk.groupTo')) ?></option>
        <?php foreach ($groups as $g): if ($isAdmin || (int) $g['id'] === (int) ($me['group_id'] ?? 0)): ?><option value="<?= $g['id'] ?>"><?= esc($g['name']) ?></option><?php endif; endforeach ?>
      </select>
      <?php // Options carry the stored English value; only the visible text is translated. ?>
      <select data-bulk="status" aria-label="<?= esc(lang('Tickets.bulk.status'), 'attr') ?>" class="<?= $bulkCtl ?> pl-2">
        <option value=""><?= esc(lang('Tickets.bulk.statusTo')) ?></option>
        <?php foreach ($statusOpts as [$s, $sl]): ?><option value="<?= esc($s, 'attr') ?>"><?= esc($sl) ?></option><?php endforeach ?>
      </select>
      <select data-bulk="priority" aria-label="<?= esc(lang('Tickets.bulk.priority'), 'attr') ?>" class="<?= $bulkCtl ?> pl-2">
        <option value=""><?= esc(lang('Tickets.bulk.priorityTo')) ?></option>
        <?php foreach ($priorityOpts as [$s, $sl]): ?><option value="<?= esc($s, 'attr') ?>"><?= esc($sl) ?></option><?php endforeach ?>
      </select>
      <button type="button" data-bulk-submit="merge" class="<?= $bulkCtl ?> px-2.5 font-medium hover:bg-ink-500 transition"><?= esc(lang('Tickets.bulk.merge')) ?></button>
      <button type="button" data-clear-selection class="ml-auto h-8 px-2 rounded-md text-[12px] text-inverse-soft hover:text-white hover:bg-white/10 transition"><?= esc(lang('Tickets.bulk.clear')) ?></button>
      <?php if (\App\Enums\Role::isManager($me['role'] ?? '')): ?>
      <span class="w-px h-5 bg-white/15" aria-hidden="true"></span>
      <button type="button" data-bulk-submit="delete" class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-md border border-alert-400/60 text-[12px] font-medium text-alert-400 hover:bg-alert-600 hover:border-alert-600 hover:text-white transition"><?= th_icon('trash', 'w-3.5 h-3.5') ?><?= esc(lang('Tickets.bulk.delete')) ?></button>
      <?php endif ?>
    </div>

    <?php // Table semantics (WCAG 1.3.1) on the flex layout: role="table" / "row" / "columnheader" / "cell".
          // Header and row cells hide at the same breakpoints, so columns always line up. ?>
    <div role="table" aria-label="<?= esc(lang('Tickets.list.title'), 'attr') ?>">
    <!-- header row -->
    <div role="row" class="flex items-center gap-3 px-4 h-9 bg-canvas border-b border-line text-[11px] font-semibold uppercase tracking-[.09em] text-faint">
      <span role="columnheader" class="flex shrink-0"><input type="checkbox" data-check-all class="w-[15px] h-[15px] rounded-sm border-line" aria-label="<?= esc(lang('Tickets.list.selectAll'), 'attr') ?>"></span>
      <span role="columnheader" class="flex-1"><?= lang('Tickets.list.results', ['count' => '<span class="font-mono normal-case tracking-normal">' . (int) $total . '</span>', 'n' => (int) $total]) ?></span>
      <span role="columnheader" class="hidden xl:block w-[150px]"><?= esc(lang('Tickets.field.requester')) ?></span>
      <span role="columnheader" class="hidden sm:block w-[86px]"><?= esc(lang('Tickets.field.status')) ?></span>
      <span role="columnheader" class="hidden lg:block w-[130px]"><?= esc(lang('Tickets.field.assignee')) ?></span>
      <span role="columnheader" class="hidden md:block w-[128px] text-right"><?= esc(lang('Tickets.field.sla')) ?></span>
      <?php // Density: remembered per browser by app.js (localStorage), applied as data-density on the list. ?>
      <span role="columnheader" class="flex shrink-0"><button type="button" data-density-toggle aria-pressed="false" aria-label="<?= esc(lang('Tickets.list.compact'), 'attr') ?>" title="<?= esc(lang('Tickets.list.compact'), 'attr') ?>"
        class="w-7 h-7 grid place-items-center rounded-md text-faint hover:text-ink hover:bg-white aria-pressed:text-ink aria-pressed:bg-white shrink-0"><?= th_icon('layers', 'w-4 h-4') ?></button></span>
    </div>

    <!-- rows -->
    <div id="ticketRows" role="rowgroup" class="group/rows" data-density="comfortable">
      <?php foreach ($list as $t):
        $s = th_sla($t);
        $requester = $users[(int) $t['requester_id']] ?? null;
        $assignee  = $t['agent_id'] ? ($users[(int) $t['agent_id']] ?? null) : null;
        $last = $lastMsgs[(int) $t['id']] ?? null;
        // "Updated by System · 22 Jul": who touched it last, then when.
        $lastLine = '';
        if ($last) {
            $who  = $last['user_id'] ? ($users[(int) $last['user_id']]['name'] ?? lang('Tickets.unknown')) : lang('Tickets.system');
            $verb = match ($last['kind']) {
                'note'        => 'note',
                'system'      => 'system',
                'description' => 'description',
                default       => 'reply',
            };
            $lastLine = lang('Tickets.last.' . $verb, ['who' => $who, 'when' => th_rel($last['created_at'])]);
        }
        $slaColor = th_sla_color($t);
        $slaLabel = th_sla_label($t);
        $menu = [
            'code' => $t['code'],
            'subject' => $t['subject'],
            'open' => th_is_open($t),
        ];
      ?>
      <div data-row role="row" class="relative border-b border-line row-hover">
        <?= th_sla_edge($t) ?>
        <div class="flex items-center gap-2 md:gap-3 px-4 py-2.5 group-data-[density=compact]/rows:py-1.5">
          <div role="cell" class="flex shrink-0"><input type="checkbox" data-check="<?= $t['id'] ?>" class="w-[15px] h-[15px] rounded-sm border-line shrink-0" aria-label="<?= esc(lang('Tickets.list.select', [$t['code']]), 'attr') ?>"></div>
          <div role="cell" class="min-w-0 flex-1 flex items-center gap-2 md:gap-3">
          <?= th_priority_dot($t['priority']) ?>
          <a href="<?= site_url('app/tickets/' . $t['code']) ?>" class="min-w-0 flex-1 text-left">
            <?php // Below md: ID, badge and SLA on one line, the full title underneath. ?>
            <div class="flex flex-wrap md:flex-nowrap items-center gap-x-2 gap-y-0.5">
              <span class="font-mono text-[11px] text-faint shrink-0"><?= esc($t['code']) ?></span>
              <?php if ((int) $t['escalated']): ?><span class="inline-flex items-center gap-1 h-[17px] px-1.5 rounded-sm bg-alert-50 text-alert text-[11px] font-bold uppercase tracking-wide shrink-0"><?= esc(lang('Tickets.list.escalated')) ?></span><?php endif ?>
              <span class="md:hidden ml-auto font-mono text-[12px] tick font-medium whitespace-nowrap" style="color:<?= $slaColor ?>"><?= $slaLabel ?></span>
              <span class="basis-full md:basis-auto min-w-0 text-[14px] font-medium text-ink md:truncate"><?= esc($t['subject']) ?></span>
            </div>
            <div class="flex items-center gap-2 mt-1 text-[12px] text-faint group-data-[density=compact]/rows:hidden">
              <?php $metaLine = ($requester['name'] ?? '—') . ' · ' . th_t('Common.type.' . $t['type'], $t['type']) . ' · ' . $t['category']; ?>
              <span class="truncate" title="<?= esc($metaLine, 'attr') ?>"><?= esc($metaLine) ?></span>
              <?php if ($lastLine): ?><span class="hidden md:inline truncate">· <?= esc($lastLine) ?></span><?php endif ?>
            </div>
          </a>
          </div>
          <?php // Long names are cut off with "…"; the full name shows on hover. ?>
          <div role="cell" class="hidden xl:flex items-center gap-1.5 w-[150px] shrink-0" title="<?= esc($requester['name'] ?? '', 'attr') ?>">
            <?= th_avatar($requester, 24) ?><span class="text-[12px] text-muted truncate"><?= esc($requester['name'] ?? '—') ?></span>
          </div>
          <div role="cell" class="hidden sm:block w-[86px] shrink-0"><?= th_status_chip($t['status']) ?></div>
          <div role="cell" class="hidden lg:flex w-[130px] shrink-0 items-center gap-1.5"<?= $assignee ? ' title="' . esc($assignee['name'], 'attr') . '"' : '' ?>>
            <?php if ($assignee): ?>
              <?= th_avatar($assignee, 24) ?><span class="text-[12px] text-muted truncate"><?= esc(explode(' ', $assignee['name'])[0]) ?></span>
            <?php else: ?>
              <span class="text-[12px] text-faint italic"><?= esc(lang('Tickets.unassigned')) ?></span>
            <?php endif ?>
          </div>
          <?php // th_sla_label() already reads as a sentence ("Breached 3d ago", "Due in 3h 20m"), so no second line. ?>
          <div role="cell" class="hidden md:block w-[128px] shrink-0" title="<?= esc(lang('Tickets.list.resolutionTarget', [th_day($t['res_due'])]), 'attr') ?>">
            <div class="text-right font-mono text-[12px] tick font-medium whitespace-nowrap" style="color:<?= $slaColor ?>"><?= $slaLabel ?></div>
            <?php // How much of the time to resolve is used, while it is still running. Past due, the text and the red edge say it. ?>
            <?php if (in_array($s['state'], ['ok', 'warn'], true)): ?>
            <div class="burn mt-1 ml-auto w-[88px] rounded-full"><i style="width:<?= $s['pct'] ?>%;background:<?= $slaColor ?>"></i></div>
            <?php endif ?>
          </div>
          <div role="cell" class="flex shrink-0"><button type="button" data-row-menu='<?= esc(json_encode($menu), 'attr') ?>' class="w-7 h-7 grid place-items-center rounded-md text-faint hover:text-ink hover:bg-canvas shrink-0" aria-label="<?= esc(lang('Tickets.list.actionsFor', [$t['code']]), 'attr') ?>"><?= th_icon('dots', 'w-4 h-4') ?></button></div>
        </div>
      </div>
      <?php endforeach ?>
    </div>
    </div>
    <?php if (! $list): ?>
      <?= th_empty('inbox', lang('Tickets.list.emptyTitle'), lang('Tickets.list.emptyBody'),
          '<a href="' . site_url('app/tickets') . '" class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border border-line bg-white text-[13px] font-medium text-ink-500 hover:bg-canvas">' . th_icon('refresh', 'w-3.5 h-3.5') . esc(lang('Tickets.list.clearFilters')) . '</a>') ?>
    <?php endif ?>
    <?= th_pager($total, $page, $perPage, site_url('app/tickets'), array_filter(['view' => $view] + $f)) ?>
  </section>
</div>
<?= $this->endSection() ?>

<?= $this->section('modals') ?>
<template id="tpl-saveView">
  <form method="post" action="<?= site_url('app/tickets/views') ?>" data-modal-title="<?= esc(lang('Tickets.view.saveTitle'), 'attr') ?>" data-modal-sub="<?= esc(lang('Tickets.view.saveSub'), 'attr') ?>" data-submit="<?= esc(lang('Tickets.view.save'), 'attr') ?>">
    <?= csrf_field() ?>
    <?php // Carry the current filters through as hidden fields. ?>
    <input type="hidden" name="view" value="<?= esc($view, 'attr') ?>">
    <?php foreach (['q', 'status', 'priority', 'type', 'category', 'source', 'group', 'agent', 'org', 'sort'] as $k): ?>
    <input type="hidden" name="<?= $k ?>" value="<?= esc($filters[$k] ?? '', 'attr') ?>">
    <?php endforeach ?>
    <div><label for="sv-name" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= esc(lang('Tickets.view.name')) ?><span class="text-alert"> *</span></label>
      <input id="sv-name" name="name" required maxlength="40" placeholder="<?= esc(lang('Tickets.view.namePlaceholder'), 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
    <label class="flex items-center gap-2 mt-3 text-[13px] text-ink-500">
      <input type="checkbox" name="shared" value="1" class="w-[15px] h-[15px] rounded-sm border-line">
      <?= esc(lang('Tickets.view.share')) ?>
    </label>
  </form>
</template>
<?= $this->endSection() ?>
