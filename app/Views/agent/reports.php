<?= $this->extend('layouts/agent') ?>
<?= $this->section('content') ?>

<div class="p-5 max-w-[1400px] mx-auto fade-in">
  <div class="flex flex-wrap items-end justify-between gap-3 mb-5">
    <div>
      <h1 class="font-display text-[24px] font-semibold text-ink"><?= lang('Reports.title') ?></h1>
      <?php
        helper('i18n');
        $scope = lang('Reports.allGroups');
        if (empty($isAdmin)) {
            foreach ($groups as $g) {
                if ((int) $g['id'] === (int) ($me['group_id'] ?? 0)) {
                    $scope = $g['name'];
                }
            }
        }
        /** @var \App\Libraries\ReportRange $rr */
        $maxRange = max(array_keys(\App\Libraries\ReportRange::PRESETS));
        // "in the last 30 days" / "from 1 March to 15 April 2026" / "on 4 July 2026"
        $inWindow = $rr->during();
      ?>
      <p class="text-[13px] text-muted mt-1"><?= lang('Reports.subtitle', ['range' => esc($rangeLabel), 'scope' => esc($scope), 'raised' => '<span class="font-mono">' . (int) $ticketsInRange . '</span>', 'resolved' => '<span class="font-mono">' . (int) $resolvedN . '</span>']) ?></p>
    </div>
    <div class="flex items-center gap-2">
      <?php // Choosing "Custom…" reloads with range=custom, which shows the date fields below (prefilled with the last 30 days). ?>
      <form method="get" action="<?= site_url('app/reports') ?>" class="flex items-center gap-2">
        <?= th_select('range', $rr->customRequested ? 'custom' : $range, array_map(static fn ($k) => [$k, lang('Reports.menu.' . $k)], ['7', '30', '90', '180', '365', 'custom']), 'data-autosubmit', lang('Reports.period')) ?>
      </form>
      <?php // Carries the current window through, so the file matches the screen. ?>
      <a href="<?= esc(site_url('app/reports/export') . '?' . http_build_query($rr->query())) ?>"
         class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border border-line bg-white text-[13px] font-medium text-ink-500 hover:bg-canvas transition"><?= th_icon('ext', 'w-3.5 h-3.5') ?><?= lang('Reports.export') ?></a>
    </div>
  </div>

  <?php if ($rr->customRequested): ?>
    <?php // Plain GET, so a custom window is a shareable, bookmarkable URL. ?>
    <form method="get" action="<?= site_url('app/reports') ?>" class="flex flex-wrap items-end gap-3 mb-4">
      <input type="hidden" name="range" value="custom">
      <?php $today = th_local(time())->format('Y-m-d'); ?>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Reports.custom.from') ?></span>
        <input name="from" type="date" required max="<?= $today ?>" value="<?= esc($rr->error ? $rr->rawFrom : (string) $rr->from, 'attr') ?>" class="h-8 px-2.5 rounded-lg border border-line bg-white text-[13px] font-mono focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Reports.custom.to') ?></span>
        <input name="to" type="date" required max="<?= $today ?>" value="<?= esc($rr->error ? $rr->rawTo : (string) $rr->to, 'attr') ?>" class="h-8 px-2.5 rounded-lg border border-line bg-white text-[13px] font-mono focus:border-brand"></label>
      <?= th_btn(esc(lang('Reports.custom.apply')), 'type="submit"', 'brand') ?>
      <span class="text-[12px] text-muted pb-1.5"><?= esc(lang('Reports.custom.hint', ['tz' => th_tz()->getName(), 'years' => \App\Libraries\ReportRange::MAX_YEARS])) ?></span>
    </form>
  <?php endif ?>
  <?php if ($rr->error): ?>
    <p role="alert" class="mb-4 rounded-lg border border-alert-100 bg-alert-50 px-3 py-2 text-[13px] text-alert"><?= esc($rr->error) ?></p>
  <?php elseif ($rr->notice): ?>
    <p role="status" class="mb-4 rounded-lg border border-signal-100 bg-signal-50 px-3 py-2 text-[13px] text-signal-text"><?= esc($rr->notice) ?></p>
  <?php endif ?>

  <?php if ($ticketsInRange === 0 && $resolvedN === 0): ?>
    <?= th_card(th_empty('chart', lang('Reports.empty.title'), lang($rr->isCustom() ? 'Reports.empty.tryDates' : ($rr->preset < $maxRange ? 'Reports.empty.tryLonger' : 'Reports.empty.body'), [$inWindow]))) ?>
  <?php else: ?>
  <?php // Two populations: "raised in window" (created_at) and "resolved in window" (resolved_at). Each tile says which.
        // Seven tiles: 4 + 3 on wide screens, so no label has to wrap. ?>
  <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4">
    <?= th_kpi(esc(lang('Reports.kpi.medianFr')), $medianFr ? th_dur($medianFr) : '—', esc(lang('Reports.kpi.medianFrSub')), 'brand') ?>
    <?= th_kpi(esc(lang('Reports.kpi.medianRes')), $medianRes ? th_dur($medianRes) : '—', esc(lang('Reports.kpi.resolvedInWindow')), 'brand') ?>
    <?= th_kpi(esc(lang('Reports.kpi.sla')), $slaPct === null ? '—' : $slaPct . '%', esc(lang($slaPct === null ? 'Reports.kpi.nothingResolved' : 'Reports.kpi.slaSub')), ($slaPct ?? 0) >= 90 ? 'brand' : 'signal') ?>
    <?= th_kpi(esc(lang('Reports.kpi.resolved')), $resolvedN, esc(lang('Reports.kpi.resolvedSub'))) ?>
    <?php // Low is good here — a high rate means "Resolved" is being called too early. ?>
    <?= th_kpi(
        esc(lang('Reports.kpi.reopen')),
        $reopenPct === null ? '—' : $reopenPct . '%',
        esc($reopenPct === null ? lang('Reports.kpi.nothingResolved') : lang('Reports.kpi.reopenSub', ['reopened' => $reopenedN, 'resolved' => $resolvedN])),
        ($reopenPct ?? 0) > 10 ? 'alert' : 'ink'
    ) ?>
    <?= th_kpi(esc(lang('Reports.kpi.time')), $timeTotal ? th_minutes($timeTotal) : '—', esc(lang($timeTotal ? 'Reports.kpi.timeSub' : 'Reports.kpi.timeNone')), 'brand') ?>
    <?= th_kpi(esc(lang('Reports.kpi.effort')), $timePerTicket ? th_minutes($timePerTicket) : '—', esc(lang('Reports.kpi.effortSub'))) ?>
  </div>

  <?php
    // Raised (created in window) and resolved (resolved in window) per bucket.
    // The bucket follows the window's length — daily up to a month, weekly up
    // to six months, monthly beyond — so there are never more than ~40 slots.
    $n     = count($series);
    $peak  = 1;
    $sumR  = 0;
    $sumS  = 0;
    foreach ($series as $b) {
        $peak = max($peak, $b['raised'], $b['resolved']);
        $sumR += $b['raised'];
        $sumS += $b['resolved'];
    }
    $slot = 24;
    $h    = 120;
    $bars = '';
    foreach ($series as $i => $b) {
        $x  = $i * $slot;
        $hr = round($b['raised'] / $peak * $h, 2);
        $hs = round($b['resolved'] / $peak * $h, 2);
        $bars .= '<g><title>' . esc(lang('Reports.chart.bar', ['title' => $b['title'], 'raised' => $b['raised'], 'resolved' => $b['resolved']])) . '</title>'
            . '<rect x="' . $x . '" y="0" width="' . $slot . '" height="' . $h . '" fill="transparent"/>'
            . '<rect x="' . ($x + 3) . '" y="' . ($h - $hr) . '" width="8.5" height="' . $hr . '" fill="currentColor" class="text-brand"/>'
            . '<rect x="' . ($x + 12.5) . '" y="' . ($h - $hs) . '" width="8.5" height="' . $hs . '" fill="currentColor" class="text-faint"/></g>';
    }
    // A handful of evenly spaced dates under the chart, first and last always.
    $ticks = '';
    $want  = min($n, 6);
    for ($k = 0; $k < $want; $k++) {
        $idx = $want === 1 ? 0 : (int) round($k * ($n - 1) / ($want - 1));
        $ticks .= '<span>' . esc($series[$idx]['label']) . '</span>';
    }
    $per = ['day' => 'day', 'week' => 'week', 'month' => 'month'][$bucket];
    echo th_card(
        th_card_head(
            esc(lang('Reports.chart.title.' . $per)),
            '<span class="inline-flex items-center gap-1.5 text-muted"><i class="w-2.5 h-2.5 rounded-xs bg-brand"></i>' . esc(lang('Reports.chart.raised')) . '</span>'
            . '<span class="inline-flex items-center gap-1.5 text-muted"><i class="w-2.5 h-2.5 rounded-xs bg-faint"></i>' . esc(lang('Reports.chart.resolved')) . '</span>'
            . '<span class="font-mono text-faint">' . esc(lang('Reports.chart.peak', [$peak])) . '</span>'
        )
        . '<div class="p-4">'
        . '<svg viewBox="0 0 ' . max(1, $n * $slot) . ' ' . $h . '" width="100%" height="140" preserveAspectRatio="none" role="img"'
        . ' aria-label="' . esc(lang('Reports.chart.aria.' . $per, ['window' => $inWindow, 'raised' => $sumR, 'resolved' => $sumS]), 'attr') . '">'
        . $bars
        . '<line x1="0" y1="' . $h . '" x2="' . ($n * $slot) . '" y2="' . $h . '" stroke="currentColor" class="text-line" vector-effect="non-scaling-stroke"/></svg>'
        . '<div class="flex justify-between gap-2 mt-1.5 font-mono text-[11px] text-faint">' . $ticks . '</div></div>',
        'mb-4'
    );
  ?>

  <?php if ($timeByAgent || $timeByCategory): ?>
  <div class="grid lg:grid-cols-2 gap-4 mb-4">
    <?php
      // Where the team's hours actually went - the question the app could not
      // answer at all before effort was recorded.
      $bar = static function (array $data, string $title): string {
          $max  = max(1, ...array_values($data ?: [1]));
          $html = '';
          foreach ($data as $k => $v) {
              $html .= '<div class="flex items-center gap-3"><span class="text-[13px] text-ink-500 w-[110px] truncate">' . esc($k) . '</span>'
                  . '<div class="flex-1 h-5 rounded-sm bg-canvas overflow-hidden"><div class="h-full bg-brand rounded-sm" style="width:' . ($v / $max) * 100 . '%"></div></div>'
                  . '<span class="font-mono text-[12px] text-muted w-[52px] text-right">' . th_minutes((int) $v) . '</span></div>';
          }

          return th_card(th_card_head(esc($title)) . '<div class="p-4 space-y-2.5">' . ($html ?: '<p class="text-[13px] text-muted">' . esc(lang('Reports.time.none')) . '</p>') . '</div>');
      };
      echo $bar($timeByAgent, lang('Reports.time.byAgent'));
      echo $bar($timeByCategory, lang('Reports.time.byCategory'));
    ?>
  </div>
  <?php endif ?>

  <div class="grid lg:grid-cols-2 gap-4 mb-4">
    <?php
      $maxSrc = max(1, ...array_values($srcs ?: [1]));
      $srcHtml = '';
      foreach ($srcs as $k => $v) {
          $srcHtml .= '<div class="flex items-center gap-3"><span class="text-[13px] text-ink-500 w-[74px]">' . esc($k) . '</span>'
              . '<div class="flex-1 h-5 rounded-sm bg-canvas overflow-hidden"><div class="h-full bg-emphasis rounded-sm" style="width:' . ($v / $maxSrc) * 100 . '%"></div></div>'
              . '<span class="font-mono text-[12px] text-muted w-6 text-right">' . $v . '</span></div>';
      }
      // Each card says why it is empty rather than rendering a blank box.
      $cardEmpty = static fn (string $msg): string => '<p class="py-6 text-center text-[13px] text-muted">' . esc($msg) . '</p>';
      echo th_card(th_card_head(esc(lang('Reports.sources.title'))) . '<div class="p-4 space-y-2.5">'
          . ($srcHtml ?: $cardEmpty(lang('Reports.noneRaised'))) . '</div>');

      // Donut
      $palette = ['#0E7C6B', '#B8760B', '#5A4FB0', '#BC332D', '#4C6EF5', '#8B93A3', '#0B6558', '#E9A23B'];
      $total = max(1, array_sum($cats));
      $arcs = '';
      $legend = '';
      $offset = 0;
      $i = 0;
      foreach ($cats as $k => $v) {
          $color = $palette[$i % count($palette)];
          $frac = $v / $total;
          $dash = $frac * 339.3;
          $arcs .= '<circle cx="60" cy="60" r="54" fill="none" stroke="' . $color . '" stroke-width="12"'
              . ' stroke-dasharray="' . $dash . ' ' . (339.3 - $dash) . '" stroke-dashoffset="' . (-$offset) . '" transform="rotate(-90 60 60)"><title>' . esc($k) . ': ' . $v . '</title></circle>';
          $legend .= '<div class="flex items-center gap-2 text-[13px]"><i class="w-2.5 h-2.5 rounded-xs" style="background:' . $color . '"></i>'
              . '<span class="text-ink-500 flex-1">' . esc($k) . '</span><span class="font-mono text-muted">' . $v . '</span>'
              . '<span class="font-mono text-faint w-9 text-right">' . round($v / $total * 100) . '%</span></div>';
          $offset += $dash;
          $i++;
      }
      $raised = array_sum($cats);
      // Track and figures follow the theme (fixed light colours vanished in dark mode).
      $donut = '<div class="flex items-center gap-5 flex-wrap">'
          . '<svg viewBox="0 0 120 120" class="w-[120px] h-[120px] shrink-0" role="img" aria-label="' . esc(lang('Reports.mix.aria', [$raised]), 'attr') . '">'
          . '<circle cx="60" cy="60" r="54" fill="none" stroke="currentColor" class="text-line" stroke-width="12"/>' . $arcs
          . '<text x="60" y="58" text-anchor="middle" class="font-mono text-ink" font-size="19" fill="currentColor">' . $raised . '</text>'
          . '<text x="60" y="72" text-anchor="middle" class="text-muted" font-size="8.5" fill="currentColor">' . esc(lang('Reports.mix.center', [$raised])) . '</text></svg>'
          . '<div class="space-y-1.5 flex-1 min-w-[140px]">' . $legend . '</div></div>';
      echo th_card(th_card_head(esc(lang('Reports.mix.title'))) . '<div class="p-4">'
          . ($cats ? $donut : $cardEmpty(lang('Reports.noneRaised'))) . '</div>');
    ?>
  </div>

  <?php
    $maxAvg = 1;
    foreach ($groupPerf as $p) {
        $maxAvg = max($maxAvg, $p['avg']);
    }
    $rows = '';
    foreach ($groupPerf as $p) {
        $tone = $p['pct'] === null ? 'text-faint' : ($p['pct'] >= 90 ? 'text-brand' : ($p['pct'] >= 75 ? 'text-signal-text' : 'text-alert'));
        $rows .= '<div><div class="flex items-center justify-between text-[13px] mb-1.5">'
            . '<span class="font-medium text-ink">' . esc($p['g']['name']) . '</span>'
            . '<span class="flex items-center gap-3 font-mono text-[12px]">'
            . '<span class="text-muted">' . esc(lang('Reports.groups.counts', ['raised' => $p['n'], 'resolved' => $p['resolved']])) . '</span>'
            . '<span class="text-ink-500">' . ($p['avg'] ? th_dur($p['avg']) : '—') . '</span>'
            . '<span class="' . $tone . '" title="' . esc(lang($p['pct'] === null ? 'Reports.groups.noRes' : 'Reports.groups.slaTitle'), 'attr') . '">' . esc(lang('Reports.groups.sla', [$p['pct'] === null ? '—' : $p['pct'] . '%'])) . '</span></span></div>'
            // The bar is average resolution time against the slowest group: longer
            // is worse, so it is neutral, not the brand "good" green.
            . '<div class="h-2 rounded-full bg-canvas overflow-hidden" title="' . esc($p['avg'] ? lang('Reports.groups.avg', [th_dur($p['avg'])]) : lang('Reports.groups.avgNone'), 'attr') . '">'
            . '<div class="h-full rounded-full bg-faint" style="width:' . ($p['avg'] / $maxAvg) * 100 . '%"></div></div></div>';
    }
    echo th_card(th_card_head(esc(lang('Reports.groups.title')), '<span class="text-muted">' . esc(lang('Reports.groups.legend')) . '</span>')
        . ($rows
            ? '<div class="px-4 pt-3 flex items-center gap-2 text-[12px] text-muted"><span class="inline-block w-6 h-2 rounded-full bg-faint"></span>' . esc(lang('Reports.groups.barHint')) . '</div>'
                . '<div class="p-4 space-y-3.5">' . $rows . '</div>'
            : $cardEmpty(lang('Reports.groups.none'))));
  ?>
  <?php endif ?>
</div>
<?= $this->endSection() ?>
