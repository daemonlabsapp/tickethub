<?php
/** @var array $retentionPlan @var array $retentionSettings @var array $retentionTotals @var string $inputCls */
$s = $retentionSettings;
$p = $retentionPlan;
$num = static fn ($n) => '<span class="font-mono">' . number_format((int) $n) . '</span>';
$field = static function (string $name, string $label, int $value, string $help) use ($inputCls) {
    return '<div><label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . $label . '</span>'
        . '<input type="number" min="0" max="3650" name="' . $name . '" value="' . $value . '" class="' . $inputCls . ' font-mono">'
        . '</label><p class="text-[12px] text-faint mt-1">' . $help . '</p></div>';
};
?>
<form method="post" action="<?= site_url('app/admin/data') ?>">
  <?= csrf_field() ?>
  <?= th_card(
      th_card_head(esc(lang('Admin.data.policy.title')), '<span class="text-muted">' . lang('Admin.data.policy.sub') . '</span>')
      . '<div class="p-4 grid sm:grid-cols-2 gap-3.5">'
      . $field('retention_closed_days', lang('Admin.data.policy.closed'), $s['closed_days'], lang('Admin.data.policy.closedHelp'))
      . '<label class="flex items-center gap-2.5 rounded-lg border border-line bg-canvas p-3 cursor-pointer self-end">'
      . '<input type="checkbox" name="retention_purge_attachments" value="1" ' . ($s['purge_attachments'] ? 'checked' : '') . ' class="w-[15px] h-[15px] rounded-sm border-line">'
      . '<span class="text-[13px] font-medium text-ink">' . lang('Admin.data.policy.attachments') . '</span></label>'
      . $field('retention_audit_days', lang('Admin.data.policy.audit'), $s['audit_days'], lang('Admin.data.policy.auditHelp'))
      . $field('retention_webhook_delivery_days', lang('Admin.data.policy.webhook'), $s['webhook_days'], lang('Admin.data.policy.webhookHelp'))
      . $field('retention_notification_days', lang('Admin.data.policy.notif'), $s['notification_days'], lang('Admin.data.policy.notifHelp'))
      . $field('retention_log_days', lang('Admin.data.policy.logs'), $s['log_days'], lang('Admin.data.policy.logsHelp'))
      . '</div>'
      . '<div class="flex items-center gap-2 px-4 py-3.5 border-t border-line bg-canvas rounded-b-xl">'
      . '<span class="text-[12px] text-muted">' . lang('Admin.data.policy.applied', ['<code class="font-mono text-[12px] bg-white border border-line rounded-sm px-1.5 py-0.5">php spark tickethub:retention</code>', '<code class="font-mono">--dry-run</code>']) . '</span>'
      . '<div class="flex-1"></div>'
      . th_btn(lang('Common.btn.save'), 'type="submit"', 'brand', '', 'md')
      . '</div>'
  ) ?>
</form>

<div class="mt-3">
<?php if (isset($p['error'])): ?>
<?= th_card('<div class="p-4 text-[13px] text-alert">' . esc(lang('Admin.data.preview.error', [$p['error']])) . '</div>') ?>
<?php else: ?>
<?php
$row = static function (string $label, string $count, string $sub) {
    return '<div class="flex flex-wrap items-center gap-3 px-4 py-2.5 border-b border-line last:border-0">'
        . '<span class="flex-1 text-[13px] text-ink">' . $label . '</span>'
        . '<span class="text-[12px] text-muted">' . $sub . '</span>'
        . '<span class="w-[90px] text-right text-[13px] font-semibold text-ink">' . $count . '</span></div>';
};
echo th_card(
    th_card_head(esc(lang('Admin.data.preview.title')), '<span class="text-muted">' . lang('Admin.data.preview.sub', ['<code class="font-mono">--dry-run</code>']) . '</span>')
    . $row(esc(lang('Admin.data.preview.closed')), $num($p['tickets']), esc($s['closed_days'] ? lang($s['purge_attachments'] ? 'Admin.data.preview.closedSub' : 'Admin.data.preview.closedSubKept', [(int) $retentionTotals['closed'], (int) $p['messages'], (int) $p['attachment_files'], round($p['attachment_bytes'] / 1024, 1)]) : lang('Admin.data.preview.off')))
    . $row(esc(lang('Admin.data.preview.audit')), $num($p['audit_rows']), esc($s['audit_days'] ? lang('Admin.data.preview.ofTotal', [(int) $retentionTotals['audit']]) : lang('Admin.data.preview.off')))
    . $row(esc(lang('Admin.data.preview.webhook')), $num($p['webhook_deliveries']), esc($s['webhook_days'] ? lang('Admin.data.preview.ofTotal', [(int) $retentionTotals['webhook']]) : lang('Admin.data.preview.off')))
    . $row(esc(lang('Admin.data.preview.notif')), $num($p['notifications']), esc($s['notification_days'] ? lang('Admin.data.preview.ofRead', [(int) $retentionTotals['notif']]) : lang('Admin.data.preview.off')))
    . $row(esc(lang('Admin.data.preview.logs')), $num(count($p['log_files'])), esc($s['log_days'] ? lang('Admin.data.preview.logsSub', [round($p['log_bytes'] / 1024, 1)]) : lang('Admin.data.preview.off')))
    . $row(esc(lang('Admin.data.preview.orphans')), $num(count($p['orphan_files'])), esc(lang('Admin.data.preview.orphansSub', [round($p['orphan_bytes'] / 1024, 1)])))
);
?>
<?php endif ?>
</div>

<?= th_card('<div class="p-4 text-[13px] text-ink-500 leading-relaxed">'
    . '<div class="text-[11px] font-semibold uppercase tracking-[.09em] text-faint mb-1.5">' . lang('Admin.data.person.title') . '</div>'
    . lang('Admin.data.person.body', ['<a href="' . site_url('app/admin/people') . '" class="font-semibold underline">' . lang('Admin.data.person.people') . '</a>', '<b>' . lang('Admin.data.person.export') . '</b>', '<b>' . lang('Admin.data.person.anonymize') . '</b>'])
    . '</div>', 'mt-3') ?>
