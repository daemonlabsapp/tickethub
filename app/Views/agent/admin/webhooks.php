<?php
/** @var array $endpoints @var array $deliveries @var bool $webhooksReady @var ?string $freshSecret @var string $inputCls */
use App\Libraries\Webhooks;

$epFields = static function (array $ep = []) use ($inputCls) {
    $subscribed = json_decode($ep['events'] ?? '[]', true) ?: [];
    $all = in_array('*', $subscribed, true);
    $html = '<div class="grid gap-3.5">'
        . '<div class="grid sm:grid-cols-2 gap-3.5">'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Common.label.name') . '<span class="text-alert"> *</span></span>'
        . '<input name="name" required value="' . esc($ep['name'] ?? '', 'attr') . '" placeholder="' . esc(lang('Admin.webhooks.field.namePlaceholder'), 'attr') . '" class="' . $inputCls . '"></label>'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">URL<span class="text-alert"> *</span></span>'
        . '<input name="url" type="url" required value="' . esc($ep['url'] ?? '', 'attr') . '" placeholder="https://example.com/hooks/tickethub" class="' . $inputCls . ' font-mono text-[12px]"></label>'
        . '</div>'
        . '<fieldset><legend class="block text-[12px] font-medium text-ink-500 mb-1.5">' . lang('Admin.webhooks.field.events') . '</legend>'
        . '<div class="grid gap-y-1.5 rounded-lg border border-line bg-canvas p-3">'
        . '<label class="inline-flex items-center gap-2 text-[13px] font-semibold text-ink"><input type="checkbox" name="events[]" value="*" ' . ($all ? 'checked' : '') . ' class="w-[15px] h-[15px] rounded-sm border-line"> ' . lang('Admin.webhooks.allEvents') . '</label>';
    foreach (Webhooks::EVENTS as $k => $label) {
        $html .= '<label class="inline-flex items-center gap-2 text-[13px] text-ink-500"><input type="checkbox" name="events[]" value="' . $k . '" ' . (in_array($k, $subscribed, true) ? 'checked' : '') . ' class="w-[15px] h-[15px] rounded-sm border-line"> <span class="font-mono text-[12px] text-faint">' . $k . '</span> ' . esc($label) . '</label>';
    }
    $html .= '</div></fieldset>';
    if ($ep) {
        $html .= '<label class="inline-flex items-center gap-2 text-[13px] text-ink-500"><input type="checkbox" name="rotate_secret" value="1" class="w-[15px] h-[15px] rounded-sm border-line"> ' . lang('Admin.webhooks.field.rotate') . '</label>';
    }

    return $html . '</div>';
};
?>
<?php if (! $webhooksReady): ?>
<?= th_card('<div class="p-4 text-[13px] text-muted">' . lang('Admin.webhooks.migrate', ['<code class="font-mono">php spark migrate</code>']) . '</div>') ?>
<?php else: ?>
<?php
$rows = '';
foreach ($endpoints as $ep) {
    $events = json_decode($ep['events'] ?? '[]', true) ?: [];
    $streak = (int) $ep['failures'];
    $rows .= '<div class="flex flex-wrap items-center gap-3 px-4 py-3 border-b border-line last:border-0">'
        . '<div class="flex-1 min-w-0"><div class="text-[13px] font-medium ' . ((int) $ep['active'] ? 'text-ink' : 'text-faint') . '">' . esc($ep['name'])
        . ($streak >= Webhooks::DISABLE_AFTER ? ' <span class="inline-flex items-center gap-1 h-[20px] px-1.5 rounded-sm border text-[11px] font-semibold bg-alert-50 text-alert border-alert-100">' . lang('Admin.webhooks.autoDisabled') . '</span>' : '') . '</div>'
        . '<div class="font-mono text-[12px] text-faint truncate">' . esc($ep['url']) . '</div>'
        . '<div class="text-[12px] text-muted mt-0.5">' . (in_array('*', $events, true) ? lang('Admin.webhooks.allEvents') : esc(implode(', ', $events))) . '</div></div>'
        . '<span class="w-[150px] text-[12px] text-muted">' . esc($ep['last_delivered_at'] ? lang('Admin.webhooks.delivered', [th_rel($ep['last_delivered_at'])]) : lang('Admin.webhooks.neverDelivered'))
        . ($ep['last_status'] !== null ? ' · <span class="font-mono ' . ((int) $ep['last_status'] >= 200 && (int) $ep['last_status'] < 300 ? 'text-brand' : 'text-alert') . '">' . (int) $ep['last_status'] . '</span>' : '')
        . ($streak ? ' · <span class="text-alert">' . esc(lang('Admin.webhooks.failing', [$streak])) . '</span>' : '') . '</span>'
        . '<form method="post" action="' . site_url('app/admin/webhooks/' . $ep['id'] . '/test') . '" class="inline">' . csrf_field() . th_btn(esc(lang('Admin.webhooks.sendTest')), 'type="submit"', 'ghost', 'zap') . '</form>'
        . th_btn(lang('Common.btn.edit'), 'data-modal="editWebhook-' . $ep['id'] . '" aria-label="' . esc(lang('Admin.webhooks.editNamed', [$ep['name']]), 'attr') . '"', 'ghost', 'edit')
        . th_toggle((bool) $ep['active'], site_url('app/admin/webhooks/' . $ep['id'] . '/toggle'), lang('Admin.webhooks.activeNamed', [$ep['name']]))
        . '</div>';
}
if (! $rows) {
    $rows = th_empty('send', lang('Admin.webhooks.emptyTitle'), lang('Admin.webhooks.emptyBody'));
}
echo th_card(
    th_card_head(esc(lang('Admin.webhooks.title')), th_btn(esc(lang('Admin.webhooks.new')), 'data-modal="addWebhook"', 'brand', 'plus'))
    . ($freshSecret
        ? '<div class="px-4 py-3 bg-brand-50 border-b border-brand-100">'
          . '<div class="text-[12px] font-semibold text-brand mb-1">' . lang('Admin.webhooks.secret.title') . '</div>'
          . '<code class="block px-2.5 py-2 rounded-lg bg-white border border-brand-100 font-mono text-[12px] text-ink break-all">' . esc($freshSecret) . '</code>'
          . '<div class="text-[12px] text-muted mt-1.5">' . lang('Admin.webhooks.secret.verify', ['<code class="font-mono">X-TicketHub-Signature: sha256=HMAC_SHA256(secret, raw body)</code>']) . '</div></div>'
        : '')
    . '<div class="px-4 py-2.5 bg-canvas border-b border-line text-[12px] text-muted">' . lang('Admin.webhooks.intro', ['<code class="font-mono">{event, occurred_at, data}</code>', '<code class="font-mono">php spark tickethub:webhooks</code>', Webhooks::DISABLE_AFTER]) . '</div>'
    . $rows
);

$dRows = '';
foreach ($deliveries as $d) {
    $ok = $d['delivered_at'] !== null;
    $pending = ! $ok && $d['next_attempt_at'] !== null;
    $chip = $ok
        ? '<span class="inline-flex items-center h-[18px] px-1.5 rounded-sm bg-brand-50 text-brand text-[11px] font-bold uppercase tracking-wide">' . lang('Admin.webhooks.status.delivered') . '</span>'
        : ($pending
            ? '<span class="inline-flex items-center h-[18px] px-1.5 rounded-sm bg-signal-50 text-signal-text text-[11px] font-bold uppercase tracking-wide">' . lang('Admin.webhooks.status.retrying') . '</span>'
            : '<span class="inline-flex items-center h-[18px] px-1.5 rounded-sm bg-alert-50 text-alert text-[11px] font-bold uppercase tracking-wide">' . lang('Admin.webhooks.status.failed') . '</span>');
    $dRows .= '<div class="flex flex-wrap md:flex-nowrap items-center gap-3 px-4 py-2 border-b border-line last:border-0">'
        . '<span class="w-[130px] font-mono text-[12px] text-muted shrink-0">' . th_date($d['created_at']) . '</span>'
        . '<span class="shrink-0 w-[76px]">' . $chip . '</span>'
        . '<span class="font-mono text-[12px] text-ink shrink-0 w-[150px] truncate">' . esc($d['event']) . '</span>'
        . '<span class="text-[13px] text-ink-500 truncate max-w-[180px]">' . esc($d['endpoint_name']) . '</span>'
        . '<span class="font-mono text-[12px] shrink-0 w-[44px] ' . ($ok ? 'text-brand' : 'text-alert') . '">' . ($d['status'] !== null ? (int) $d['status'] : '—') . '</span>'
        . '<span class="flex-1 min-w-0 text-[12px] text-muted truncate" title="' . esc((string) $d['response_excerpt'], 'attr') . '">' . esc(mb_substr((string) $d['response_excerpt'], 0, 90)) . '</span>'
        . '<span class="text-[11px] text-faint shrink-0">' . esc($pending ? lang('Admin.webhooks.attemptsNext', [(int) $d['attempts'], th_rel($d['next_attempt_at'])]) : lang('Admin.webhooks.attempts', [(int) $d['attempts']])) . '</span>'
        . ($ok ? '' : '<form method="post" action="' . site_url('app/admin/webhooks/deliveries/' . $d['id'] . '/retry') . '" class="inline">' . csrf_field() . th_btn(esc(lang('Admin.webhooks.retry')), 'type="submit"', 'ghost', 'refresh') . '</form>')
        . '</div>';
}
if (! $dRows) {
    $dRows = th_empty('send', lang('Admin.webhooks.deliveriesEmptyTitle'), lang('Admin.webhooks.deliveriesEmptyBody'));
}
echo '<div class="mt-3">' . th_card(th_card_head(esc(lang('Admin.webhooks.deliveries')), '<span class="text-muted">' . lang('Admin.webhooks.latest', [40]) . '</span>') . $dRows) . '</div>';

$allowPrivate = (\App\Libraries\Settings::get('outbound_allow_private') === '1');
echo '<form method="post" action="' . site_url('app/admin/webhooks/outbound-policy') . '" class="mt-3">' . csrf_field()
    . th_card('<div class="flex flex-wrap items-center gap-3 p-4">'
        . '<span class="w-8 h-8 rounded-lg bg-canvas border border-line grid place-items-center text-muted">' . th_icon('shield', 'w-4 h-4') . '</span>'
        . '<div class="flex-1 min-w-[260px]"><div class="text-[13px] font-medium text-ink">' . lang('Admin.webhooks.private.title') . '</div>'
        . '<div class="text-[12px] text-muted">' . lang('Admin.webhooks.private.body') . '</div></div>'
        . '<label class="inline-flex items-center gap-2 text-[13px] text-ink-500"><input type="checkbox" name="outbound_allow_private" value="1" ' . ($allowPrivate ? 'checked' : '') . ' class="w-[15px] h-[15px] rounded-sm border-line"> ' . lang('Admin.webhooks.private.allow') . '<span class="sr-only"> ' . lang('Admin.webhooks.private.allowSr') . '</span></label>'
        . th_btn(lang('Common.btn.save'), 'type="submit"', 'brand')
        . '</div>')
    . '</form>';
?>

<template id="tpl-addWebhook">
  <form method="post" action="<?= site_url('app/admin/webhooks') ?>" data-modal-title="<?= esc(lang('Admin.webhooks.new'), 'attr') ?>" data-modal-width="max-w-232" data-submit="<?= esc(lang('Admin.webhooks.create'), 'attr') ?>">
    <?= csrf_field() ?>
    <?= $epFields() ?>
  </form>
</template>

<?php foreach ($endpoints as $ep): ?>
<template id="tpl-editWebhook-<?= $ep['id'] ?>">
  <div data-modal-title="<?= esc(lang('Admin.webhooks.editNamed', [$ep['name']]), 'attr') ?>" data-modal-width="max-w-232" data-submit="<?= esc(lang('Common.btn.save'), 'attr') ?>">
    <form method="post" action="<?= site_url('app/admin/webhooks/' . $ep['id']) ?>" data-primary>
      <?= csrf_field() ?>
      <?= $epFields($ep) ?>
    </form>
    <form method="post" action="<?= site_url('app/admin/webhooks/' . $ep['id'] . '/delete') ?>" class="mt-3 pt-1"
          data-confirm="<?= esc(lang('Admin.webhooks.deleteConfirm', [$ep['name']]), 'attr') ?>" data-confirm-label="<?= esc(lang('Admin.webhooks.delete'), 'attr') ?>" data-confirm-title="<?= esc(lang('Admin.webhooks.deleteTitle'), 'attr') ?>">
      <?= csrf_field() ?>
      <?= th_btn(lang('Admin.webhooks.delete'), 'type="submit"', 'danger', 'trash') ?>
    </form>
  </div>
</template>
<?php endforeach ?>
<?php endif ?>
