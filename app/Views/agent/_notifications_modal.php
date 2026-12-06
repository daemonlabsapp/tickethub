<?php
/*
 * Notifications panel: fetched into the anchored popover under the bell
 * (data-fetch-popover in layouts/agent.php). Vars: unread, recent (stored
 * rows), overdue (newest 3 past-due tickets), overdueCount, overduePaused,
 * mentions, approvals, announcement, seen (['at' => datetime, 'change' => id]).
 *
 * Stored rows have their own read_at. Computed items (breaches, follow-ups,
 * approvals, the announcement) count as unread when newer than the user's
 * last "Mark all read" — the seen marker.
 */
helper('i18n');
$seenAt     = $seen['at'] ?? '1970-01-01 00:00:00';
$seenChange = (int) ($seen['change'] ?? 0);

$dot = '<i class="w-2 h-2 rounded-full bg-brand shrink-0" aria-hidden="true"></i>';
$sr  = static fn (bool $isNew) => $isNew ? '<span class="sr-only">' . esc(lang('Notifications.unread')) . ' </span>' : '';

/* One row. $url makes it a link; $time is a short relative time shown on the right. */
$row = static function (string $ic, string $tone, string $title, string $sub, ?string $url = null, string $time = '', bool $isNew = false) use ($dot, $sr) {
    $tag  = $url ? 'a' : 'div';
    $href = $url ? ' href="' . esc($url, 'attr') . '"' : '';

    return '<' . $tag . $href . ' class="w-full flex gap-3 p-2.5 rounded-lg ' . ($url ? 'hover:bg-canvas' : '') . ' text-left">'
        . '<span class="w-7 h-7 rounded-lg grid place-items-center shrink-0 ' . $tone . '" aria-hidden="true">' . th_icon($ic, 'w-3.5 h-3.5') . '</span>'
        . '<span class="min-w-0 flex-1">' . $sr($isNew)
        . '<span class="flex items-baseline gap-2"><span class="flex-1 min-w-0 text-[13px] font-medium text-ink truncate">' . esc($title) . '</span>'
        . ($time !== '' ? '<span class="shrink-0 text-[11px] text-faint">' . esc($time) . '</span>' : '') . '</span>'
        . '<span class="block text-[12px] text-muted truncate">' . esc($sub) . '</span></span>'
        . '<span class="w-2 pt-1.5 shrink-0">' . ($isNew ? $dot : '') . '</span>'
        . '</' . $tag . '>';
};

// Stored rows post to the read endpoint, which marks them and follows the link.
$kindStyle = [
    'assigned'  => ['user', 'bg-brand-50 text-brand'],
    'reply'     => ['send', 'bg-canvas text-muted'],
    'escalated' => ['warn', 'bg-alert-50 text-alert'],
    'approval'  => ['lock', 'bg-signal-50 text-signal-text'],
    'task'      => ['check', 'bg-canvas text-muted'],
];
$persisted = static function (array $n, bool $isRead) use ($kindStyle, $dot, $sr) {
    [$ic, $tone] = $kindStyle[$n['kind']] ?? ['bell', 'bg-canvas text-muted'];

    return '<form method="post" action="' . site_url('app/notifications/' . $n['id'] . '/read') . '" class="m-0">' . csrf_field()
        . '<button type="submit" class="w-full flex gap-3 p-2.5 rounded-lg hover:bg-canvas text-left">'
        . '<span class="w-7 h-7 rounded-lg grid place-items-center shrink-0 ' . $tone . '" aria-hidden="true">' . th_icon($ic, 'w-3.5 h-3.5') . '</span>'
        . '<span class="min-w-0 flex-1">' . $sr(! $isRead)
        . '<span class="flex items-baseline gap-2"><span class="flex-1 min-w-0 text-[13px] ' . ($isRead ? 'font-normal text-muted' : 'font-medium text-ink') . ' truncate">' . esc($n['title']) . '</span>'
        . '<span class="shrink-0 text-[11px] text-faint">' . esc(th_rel($n['created_at'])) . '</span></span>'
        . ($n['body'] ? '<span class="block text-[12px] text-muted truncate">' . esc($n['body']) . '</span>' : '') . '</span>'
        . '<span class="w-2 pt-1.5 shrink-0">' . (! $isRead ? $dot : '') . '</span>'
        . '</button></form>';
};

$heading = static fn (string $label) => '<div class="px-2.5 pt-2.5 pb-1 text-[11px] font-semibold uppercase tracking-[.09em] text-faint">' . esc($label) . '</div>';

/* ---- build the "Needs attention" rows, collapsing repeats ---- */
$attention = '';
$anyNew    = (bool) $unread;

if ($overdueCount > 0) {
    $latest = $overdue[0] ?? null; // newest breach first
    $isNew  = $latest && (string) $latest['res_due'] > $seenAt;
    $anyNew = $anyNew || $isNew;
    if ($overdueCount <= 2) {
        foreach ($overdue as $t) {
            $tNew = (string) $t['res_due'] > $seenAt;
            $attention .= $row('warn', 'bg-alert-50 text-alert', lang('Notifications.breached', [$t['code']]),
                ! empty($t['paused_at']) ? lang('Notifications.pausedSuffix', [$t['subject']]) : $t['subject'],
                site_url('app/tickets/' . $t['code']), th_rel($t['res_due']), $tNew);
        }
    } else {
        $sub = $overduePaused > 0 ? lang('Notifications.pausedMany', [$overduePaused]) : lang('Notifications.viewPastDue');
        $attention .= $row('warn', 'bg-alert-50 text-alert', lang('Notifications.breachedMany', [$overdueCount]), $sub,
            site_url('app/tickets?view=overdue'), $latest ? th_rel($latest['res_due']) : '', $isNew);
    }
}

if ($mentions) {
    if (count($mentions) <= 2) {
        foreach ($mentions as $t) {
            $tNew = (string) $t['updated_at'] > $seenAt;
            $anyNew = $anyNew || $tNew;
            $attention .= $row('clock', 'bg-signal-50 text-signal-text', lang('Notifications.followUp', [$t['code']]), $t['subject'],
                site_url('app/tickets/' . $t['code']), th_rel($t['updated_at']), $tNew);
        }
    } else {
        $tNew = (string) $mentions[0]['updated_at'] > $seenAt;
        $anyNew = $anyNew || $tNew;
        $attention .= $row('clock', 'bg-signal-50 text-signal-text', lang('Notifications.pendingMany', [count($mentions)]), lang('Notifications.pendingSub'),
            site_url('app/tickets?view=mine&status=Pending'), th_rel($mentions[0]['updated_at']), $tNew);
    }
}

if ($approvals) {
    if (count($approvals) <= 2) {
        foreach ($approvals as $c) {
            $cNew = (int) $c['id'] > $seenChange;
            $anyNew = $anyNew || $cNew;
            $attention .= $row('branch', 'bg-violet-50 text-violet', lang('Notifications.approval', [$c['code']]),
                lang('Notifications.approvalSub', ['title' => $c['title'], 'when' => th_rel($c['window_at'])]), site_url('app/changes'), '', $cNew);
        }
    } else {
        $cNew = (int) $approvals[0]['id'] > $seenChange;
        $anyNew = $anyNew || $cNew;
        $attention .= $row('branch', 'bg-violet-50 text-violet', lang('Notifications.approvalsMany', [count($approvals)]), lang('Notifications.viewChanges'),
            site_url('app/changes'), '', $cNew);
    }
}

if ($announcement) {
    $aNew = (string) $announcement['created_at'] > $seenAt;
    $anyNew = $anyNew || $aNew;
    $attention .= $row('bell', 'bg-canvas text-muted', $announcement['title'], (string) ($announcement['body'] ?? ''),
        null, th_rel($announcement['created_at']), $aNew);
}
?>
<div class="flex flex-col max-h-[min(70vh,560px)]">
  <div class="flex items-center justify-between gap-3 px-4 h-12 border-b border-line shrink-0">
    <h2 class="font-display text-[14px] font-semibold text-ink"><?= lang('Notifications.title') ?></h2>
    <?php if ($anyNew): ?>
    <form method="post" action="<?= site_url('app/notifications/read') ?>" class="m-0"><?= csrf_field() ?>
      <button type="submit" class="h-7 px-2 -mr-2 rounded-md text-[12px] font-medium text-brand hover:bg-brand-50"><?= lang('Notifications.markAllRead') ?></button></form>
    <?php endif ?>
  </div>

  <div class="flex-1 min-h-0 overflow-y-auto p-1.5">
    <?php
      if ($unread) {
          echo $heading(lang('Notifications.new', [count($unread)]));
          foreach ($unread as $n) {
              echo $persisted($n, false);
          }
      }
      if ($attention !== '') {
          echo $heading(lang('Notifications.attention')) . $attention;
      }
      if ($recent) {
          echo $heading(lang('Notifications.earlier'));
          foreach ($recent as $n) {
              echo $persisted($n, true);
          }
      }
      if (! $unread && ! $recent && $attention === '') {
          echo '<p class="px-3 py-8 text-center text-[13px] text-muted">' . esc(lang('Notifications.caughtUp')) . '</p>';
      }
    ?>
  </div>

  <div class="flex items-center justify-between gap-3 px-4 h-11 border-t border-line bg-canvas shrink-0">
    <a href="<?= site_url('account/notifications') ?>" class="inline-flex items-center gap-1.5 text-[12px] font-medium text-ink-500 hover:text-ink"><?= th_icon('cog', 'w-3.5 h-3.5') ?> <?= lang('Notifications.prefs') ?></a>
    <a href="<?= site_url('app/tickets?view=overdue') ?>" class="text-[12px] text-muted hover:text-ink"><?= lang('Notifications.pastDueQueue') ?></a>
  </div>
</div>
