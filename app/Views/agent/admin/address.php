<?php
/** @var array $addrState @var ?array $addrCert @var array $addrIssues @var array $addrLinks @var bool $addrRootCa */
use App\Libraries\SiteAddress;

$cfg      = $addrState['config'];
$req      = $addrState['request'];
$plat     = $cfg['platform'];
$base     = SiteAddress::parse($cfg['baseURL']);
$https    = $base['scheme'] === 'https';
$docker   = $plat['docker'];
$modes    = [
    'auto'     => [lang('Admin.address.mode.auto'), lang('Admin.address.mode.autoSub')],
    'dns'      => [lang('Admin.address.mode.dns'), lang('Admin.address.mode.dnsSub', [$plat['provider'] ?: lang('Admin.address.mode.notSet')])],
    'files'    => [lang('Admin.address.mode.files'), lang('Admin.address.mode.filesSub')],
    'internal' => [lang('Admin.address.mode.internal'), lang('Admin.address.mode.internalSub')],
    'upstream' => [lang('Admin.address.mode.upstream'), lang('Admin.address.mode.upstreamSub')],
];
$modeLabel = $docker
    ? ($plat['domain'] === '' ? [lang('Admin.address.mode.demo'), lang('Admin.address.mode.demoSub')] : ($modes[$plat['tls'] ?: 'auto'] ?? [lang('Admin.address.mode.unknown', [$plat['tls']]), lang('Admin.address.mode.unknownSub')]))
    : [lang('Admin.address.mode.manual'), lang('Admin.address.mode.manualSub')];
$chip = static fn (string $text, string $tone) => '<span class="inline-flex items-center h-[20px] px-1.5 rounded-sm text-[11px] font-bold uppercase tracking-wide '
    . ['ok' => 'bg-brand-50 text-brand', 'warn' => 'bg-signal-50 text-signal-text', 'bad' => 'bg-alert-50 text-alert', 'neutral' => 'bg-canvas text-muted border border-line'][$tone]
    . '">' . $text . '</span>';
$row = static fn (string $label, string $value) => '<div class="flex flex-wrap items-start gap-x-4 gap-y-1 px-4 py-2.5 border-b border-line last:border-0">'
    . '<span class="w-[190px] shrink-0 text-[13px] text-muted">' . $label . '</span><span class="flex-1 min-w-0 text-[13px] text-ink break-words">' . $value . '</span></div>';
$code = static fn (string $s) => '<pre class="mt-2 px-3 py-2 rounded-lg bg-canvas border border-line font-mono text-[12px] text-ink whitespace-pre-wrap break-all">' . esc($s) . '</pre>';
$worst = array_reduce($addrIssues, static fn ($w, $i) => max($w, ['info' => 0, 'warning' => 1, 'error' => 2][$i['level']]), -1);
?>

<?= th_card(
    th_card_head(esc(lang('Admin.address.title')), $worst === 2 ? $chip(esc(lang('Admin.address.chip.bad')), 'bad') : ($worst === 1 ? $chip(esc(lang('Admin.address.chip.warn')), 'warn') : $chip(esc(lang('Admin.address.chip.ok')), 'ok')))
    . '<div class="px-4 py-4 flex flex-wrap items-center gap-3 border-b border-line">'
    . th_icon($https ? 'lock' : 'warn', 'w-5 h-5 ' . ($https ? 'text-brand' : 'text-signal-text'))
    . '<span class="font-mono text-[16px] font-semibold text-ink break-all">' . esc($cfg['baseURL']) . '</span>'
    . '<button type="button" data-copy="' . esc($cfg['baseURL'], 'attr') . '" class="text-[12px] text-brand font-medium hover:underline">' . lang('Admin.address.copy') . '</button>'
    . '</div>'
    . $row('HTTPS', esc($https ? ($cfg['forceHttps'] ? lang('Admin.address.https.on') : lang('Admin.address.https.noRedirect')) : lang('Admin.address.https.off')))
    . $row(esc(lang('Admin.address.certificates')), '<b class="font-semibold">' . esc($modeLabel[0]) . '</b><div class="text-[12px] text-muted mt-0.5">' . esc($modeLabel[1]) . '</div>')
    . $row(esc(lang('Admin.address.environment')), esc($cfg['environment']) . ($docker ? ' · Docker' : ''))
    . $row(esc(lang('Admin.address.reachedAs')), esc(($req['secure'] ? 'https' : 'http') . '://' . $req['host']) . ' <span class="text-muted">' . esc(lang('Admin.address.from', [$req['remote'] ?: lang('Admin.address.unknown')])) . '</span>'
        . ($req['xfp'] !== '' || $req['xff'] !== ''
            ? '<div class="text-[12px] text-muted mt-0.5">' . lang('Admin.address.viaProxy', [esc($req['xfp'] ?: '—'), ($req['trusted'] ? '<span class="text-brand font-medium">' . lang('Admin.address.trusted') . '</span>' : '<span class="text-alert font-medium">' . lang('Admin.address.notTrusted') . '</span>')]) . '</div>'
            : ''))
) ?>

<div class="mt-3">
<?php
if ($addrIssues === []) {
    echo th_card('<div class="flex items-center gap-3 px-4 py-4 text-[13px] text-ink">' . th_icon('check', 'w-4 h-4 text-brand') . ($https ? lang('Admin.address.allGoodHttps') : lang('Admin.address.allGood')) . '</div>');
} else {
    $html = '';
    foreach ($addrIssues as $i) {
        $tone = ['error' => ['warn', 'text-alert', 'border-l-alert'], 'warning' => ['warn', 'text-signal-text', 'border-l-signal'], 'info' => ['note', 'text-muted', 'border-l-line']][$i['level']];
        $html .= '<div class="flex items-start gap-3 px-4 py-3.5 border-b border-line last:border-0 border-l-[3px] ' . $tone[2] . '">'
            . th_icon($tone[0], 'w-4 h-4 mt-0.5 shrink-0 ' . $tone[1])
            . '<div class="flex-1 min-w-0"><div class="text-[13px] font-semibold text-ink">' . esc($i['title']) . '</div>'
            . '<p class="text-[13px] text-ink-500 mt-1 leading-relaxed">' . esc($i['detail']) . '</p>'
            . (isset($i['fix']) ? '<div class="mt-2 text-[12px] text-muted">' . esc(lang('Admin.address.fixIn', [$i['fixWhere'] ?? ''])) . '</div>' . $code($i['fix']) : '')
            . '</div></div>';
    }
    echo th_card(th_card_head(esc(lang('Admin.address.whatToFix')), '<span class="text-muted">' . esc(lang('Admin.address.items', [count($addrIssues)])) . '</span>') . $html);
}
?>
</div>

<?php if ($https): ?>
<div class="mt-3">
<?php
$c = $addrCert;
$recheck = '<a href="' . site_url('app/admin/address?recheck=1') . '" class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border border-line bg-white text-[13px] font-medium text-ink-500 hover:bg-canvas">' . th_icon('refresh', 'w-3.5 h-3.5') . lang('Admin.address.checkAgain') . '</a>';
if ($c === null || ! empty($c['error'])) {
    $body = $row(esc(lang('Admin.address.status')), '<span class="text-signal-text">' . lang('Admin.address.couldNotRead') . '</span>' . ($c ? ' — ' . esc($c['error']) . ' <span class="text-muted">(' . esc($c['target']) . ')</span>' : ''));
} else {
    $days = (int) floor(($c['validTo'] - time()) / 86400);
    $body = $row(esc(lang('Admin.address.issuedFor')), esc(implode(', ', $c['names'])))
        . $row(esc(lang('Admin.address.issuedBy')), esc($c['issuer'] ?: $c['issuerCN']) . ($c['issuerCN'] && $c['issuerCN'] !== $c['issuer'] ? ' <span class="text-muted">(' . esc($c['issuerCN']) . ')</span>' : ''))
        . $row(esc(lang('Admin.address.validUntil')), esc(gmdate('j M Y', $c['validTo'])) . ' ' . ($days < 0 ? $chip(esc(lang('Admin.address.expired')), 'bad') : ($days < 30 ? $chip(esc(lang('Admin.address.daysLeft', [$days])), 'warn') : $chip(esc(lang('Admin.address.daysLeft', [$days])), 'ok'))))
        . $row(esc(lang('Admin.address.trustedByServer')), $c['trusted'] ? lang('Common.btn.yes') : lang('Common.btn.no') . ' <span class="text-muted">— ' . esc($c['trustError'] ?: lang('Admin.address.issuerNotTrusted')) . '</span>');
}
echo th_card(th_card_head(esc(lang('Admin.address.certificate')), '<span class="text-muted">' . ($c ? esc(lang('Admin.address.checked', [th_rel(date('Y-m-d H:i:s', $c['checkedAt']))])) : '') . '</span>' . $recheck) . $body);
?>
</div>
<?php endif ?>

<?php if ($docker && $plat['tls'] === 'internal'): ?>
<div class="mt-3">
<?= th_card(
    th_card_head(esc(lang('Admin.address.trust.title')), $addrRootCa ? '<a href="' . site_url('app/admin/address/root-ca') . '" class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg bg-brand text-white text-[13px] font-semibold hover:bg-brand-600">' . th_icon('down', 'w-3.5 h-3.5') . lang('Admin.address.trust.download') . '</a>' : '')
    . '<div class="p-4 text-[13px] text-ink-500 leading-relaxed space-y-2">'
    . '<p class="rounded-lg border border-signal-100 bg-signal-50 px-3 py-2 text-ink">' . lang('Admin.address.trust.warning', ['<b>' . lang('Admin.address.trust.everyWebsite') . '</b>', '<code class="font-mono">caddy_data</code>', '<code class="font-mono">TICKETHUB_TLS=files</code>', '<code class="font-mono">dns</code>']) . '</p>'
    . '<p>' . lang('Admin.address.trust.install', ['<b>' . lang('Admin.address.trust.rootAuthority') . '</b>']) . '</p>'
    . '<p>' . lang('Admin.address.trust.windowsMany', ['<b>' . lang('Admin.address.trust.windowsManyLabel') . '</b>']) . '</p>'
    . '<p>' . lang('Admin.address.trust.windowsOne', ['<b>' . lang('Admin.address.trust.windowsOneLabel') . '</b>']) . '</p>'
    . '<p>' . lang('Admin.address.trust.macos', ['<b>macOS</b>', '<b>Firefox</b>']) . '</p>'
    . ($addrRootCa ? '' : '<p class="text-signal-text">' . lang('Admin.address.trust.pending', ['<code class="font-mono">docker compose cp caddy:/data/tickethub-root-ca.crt .</code>']) . '</p>')
    . '</div>'
) ?>
</div>
<?php endif ?>

<div class="mt-3">
<?php
if ($docker) {
    $howto = '<p>' . lang('Admin.address.how.docker', ['<code class="font-mono">.env</code>', '<code class="font-mono">compose.yaml</code>', '<code class="font-mono">docker compose up -d</code>']) . '</p>'
        . $code("# Public name people type. Empty = local demo on http://localhost\nTICKETHUB_DOMAIN=helpdesk.example.com\n\n# auto     = Let's Encrypt (public site, ports 80+443 open to the internet)\n# dns      = Let's Encrypt via your DNS provider (internal sites; see docs/https.md)\n# files    = your own certificate: certs/tls.crt + tls.key\n# internal = TicketHub's own authority (install its root on client PCs)\n# upstream = something in front already does HTTPS\nTICKETHUB_TLS=auto");
} else {
    $howto = '<p>' . lang('Admin.address.how.manual') . '</p>'
        . $code('php spark tickethub:url https://helpdesk.example.com/')
        . '<p class="mt-2">' . lang('Admin.address.how.manualAfter', ['<code class="font-mono">.env</code>', '<a class="text-brand font-medium hover:underline" href="https://github.com/iamtherealtim/tickethub/blob/main/docs/https.md" target="_blank" rel="noopener">' . lang('Admin.address.how.setupsLink') . '</a>', '<code class="font-mono">--trust-proxy=&lt;' . esc(lang('Admin.address.how.itsIp')) . '&gt;</code>']) . '</p>';
}
echo th_card(th_card_head(esc(lang('Admin.address.how.title'))) . '<div class="p-4 text-[13px] text-ink-500 leading-relaxed">' . $howto
    . '<p class="mt-2 text-muted">' . lang('Admin.address.how.notEditable') . '</p></div>');
?>
</div>

<div class="mt-3">
<?php
$rows = '';
foreach ($addrLinks as [$label, $url]) {
    $rows .= '<div class="flex flex-wrap md:flex-nowrap items-center gap-3 px-4 py-2.5 border-b border-line last:border-0">'
        . '<span class="md:w-[300px] shrink-0 text-[13px] text-muted">' . esc($label) . '</span>'
        . '<code class="flex-1 min-w-0 font-mono text-[12px] text-ink break-all">' . esc($url) . '</code>'
        . '<button type="button" data-copy="' . esc($url, 'attr') . '" class="text-[12px] text-brand font-medium hover:underline shrink-0">' . lang('Admin.address.copy') . '</button></div>';
}
echo th_card(th_card_head(esc(lang('Admin.address.links.title')), '<span class="text-muted">' . lang('Admin.address.links.sub') . '</span>') . $rows);
?>
</div>
