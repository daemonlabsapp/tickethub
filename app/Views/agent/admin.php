<?= $this->extend('layouts/agent') ?>
<?= $this->section('content') ?>

<?php
helper('i18n');
// A translated sentence that carries markup: the text is escaped, then each %%n%% token
// is swapped for the (already safe) HTML in $html[n]. Keeps <code>/<a>/<b> out of the language files.
$tx = static function (string $key, array $html = [], array $args = []): string {
    $tokens = [];
    foreach (array_keys($html) as $i) {
        $tokens[$i] = '%%' . $i . '%%';
    }
    $out = esc(lang($key, $args + $tokens));

    return $tokens ? strtr($out, array_combine($tokens, $html)) : $out;
};
$tabs = [
    ['agents', esc(lang('Admin.tab.agents')), 'users'], ['people', esc(lang('Admin.tab.people')), 'user'], ['groups', esc(lang('Admin.tab.groups')), 'layers'],
    ['routing', esc(lang('Admin.tab.routing')), 'branch'], ['sla', esc(lang('Admin.tab.sla')), 'clock'], ['hours', esc(lang('Admin.tab.hours')), 'clock'],
    ['rules', esc(lang('Admin.tab.rules')), 'zap'], ['fields', esc(lang('Admin.tab.fields')), 'note'], ['email', esc(lang('Admin.tab.email')), 'mail'],
    ['mail', esc(lang('Admin.tab.mail')), 'send'], ['sso', esc(lang('Admin.tab.sso')), 'shield'], ['integrations', esc(lang('Admin.tab.integrations')), 'link'],
    ['audit', esc(lang('Admin.tab.audit')), 'book'],
];
// Plug-in tabs: app/Views/agent/admin/<id>.tab.php returns ['label', 'icon', 'order' (int, tabs above are 10..130)].
$pluginTabs = [];
foreach (glob(APPPATH . 'Views/agent/admin/*.tab.php') ?: [] as $tabFile) {
    $meta = include $tabFile;
    $pluginTabs[] = [basename($tabFile, '.tab.php'), $meta['label'] ?? basename($tabFile, '.tab.php'), $meta['icon'] ?? 'link', (int) ($meta['order'] ?? 200)];
}
if ($pluginTabs) {
    $i = 0;
    $tabs = array_map(static function ($t) use (&$i) { $i += 10; return [$t[0], $t[1], $t[2], $i]; }, $tabs);
    $tabs = array_merge($tabs, $pluginTabs);
    usort($tabs, static fn ($a, $b) => $a[3] <=> $b[3]);
}
// Side-nav sections. A tab not listed here (a new plug-in) lands in the last section.
$navSections = [
    lang('Admin.nav.people')   => ['agents', 'people', 'import', 'orgs', 'groups'],
    lang('Admin.nav.service')  => ['routing', 'sla', 'hours', 'rules'],
    lang('Admin.nav.setup')    => ['categories', 'templates', 'fields', 'canned'],
    lang('Admin.nav.email')    => ['email', 'mail'],
    lang('Admin.nav.platform') => ['branding', 'address', 'sso', 'identity', 'integrations', 'webhooks', 'audit', 'data'],
];
$tabsById = [];
foreach ($tabs as $t) {
    $tabsById[$t[0]] = $t;
}
$navGroups = [];
foreach ($navSections as $heading => $ids) {
    foreach ($ids as $id) {
        if (isset($tabsById[$id])) {
            $navGroups[$heading][] = $tabsById[$id];
            unset($tabsById[$id]);
        }
    }
}
foreach ($tabsById as $t) {
    $navGroups[lang('Admin.nav.platform')][] = $t;
}
// The landing tab (agents) and the tabs that store secrets show the full encryption
// warning; every other tab gets a one-line version with the fix behind a disclosure.
$fullAlertTabs = ['agents', 'mail', 'sso', 'identity', 'integrations', 'webhooks'];
$groupsById = [];
foreach ($groups as $g) {
    $groupsById[(int) $g['id']] = $g;
}
$opLabels = [
    'contains' => lang('Admin.rules.op.contains'), 'not_contains' => lang('Admin.rules.op.not_contains'), 'equals' => lang('Admin.rules.op.equals'),
    'not_equals' => lang('Admin.rules.op.not_equals'), 'starts_with' => lang('Admin.rules.op.starts_with'), 'gte' => '≥',
];
$fieldLabels = [
    'subject' => lang('Admin.rules.field.subject'), 'description' => lang('Admin.rules.field.description'), 'category' => lang('Admin.rules.field.category'),
    'priority' => lang('Admin.rules.field.priority'), 'status' => lang('Admin.rules.field.status'), 'type' => lang('Admin.rules.field.type'),
    'source' => lang('Admin.rules.field.source'), 'group' => lang('Admin.rules.field.group'), 'tag' => lang('Admin.rules.field.tag'),
    'requester_email' => lang('Admin.rules.field.requester_email'), 'hours_since_created' => lang('Admin.rules.field.hours_since_created'),
    'hours_since_updated' => lang('Admin.rules.field.hours_since_updated'), 'hours_since_resolved' => lang('Admin.rules.field.hours_since_resolved'),
    'sla_pct' => lang('Admin.rules.field.sla_pct'),
];
$inputCls = 'w-full h-9 px-2.5 rounded-lg border border-line bg-white text-[13px] placeholder:text-faint focus:border-brand';
$hoursById = [];
foreach ($hours as $h) {
    $hoursById[(int) $h['id']] = $h;
}
$orgsById = [];
foreach ($orgs ?? [] as $o) {
    $orgsById[(int) $o['id']] = $o;
}
// Organization <select> for the people forms; empty until the migration has run.
$orgSelect = static function (?int $current) use ($orgs) {
    $html = '<select name="org_id" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]"><option value="">' . esc(lang('Admin.people.noOrg')) . '</option>';
    foreach ($orgs ?? [] as $o) {
        $html .= '<option value="' . (int) $o['id'] . '"' . ((int) $o['id'] === (int) $current ? ' selected' : '') . '>' . esc($o['name']) . '</option>';
    }

    return $html . '</select>';
};
?>
<div class="p-5 max-w-[1400px] mx-auto fade-in">
  <div class="mb-5">
    <h1 class="font-display text-[24px] font-semibold text-ink"><?= lang('Admin.page.title') ?></h1>
    <p class="text-[13px] text-muted mt-1"><?= lang('Admin.page.intro') ?></p>
  </div>
  <?php if (! \App\Libraries\Settings::encryptionAvailable()): ?>
  <?php $encFix = esc(lang('Admin.enc.fix', ['{cmd}'])); $encFix = str_replace('{cmd}', '<code class="font-mono text-[12px]">php spark key:generate</code>', $encFix); ?>
  <?php if (in_array($tab, $fullAlertTabs, true)): ?>
  <div class="mb-4 rounded-xl border border-alert/40 bg-alert/5 px-4 py-3 text-[13px] text-ink flex items-start gap-2.5">
    <span class="text-alert mt-0.5"><?= th_icon('shield', 'w-4 h-4') ?></span>
    <div><b><?= lang('Admin.enc.title') ?></b>
      <span class="text-muted"><?= $encFix ?></span></div>
  </div>
  <?php else: ?>
  <details class="group mb-4 rounded-lg border border-alert/40 bg-alert/5 px-3 text-[13px] text-ink">
    <summary class="flex items-center gap-2 h-9 cursor-pointer list-none [&::-webkit-details-marker]:hidden">
      <span class="text-alert shrink-0"><?= th_icon('shield', 'w-4 h-4') ?></span>
      <span class="min-w-0 flex-1 truncate"><b class="font-semibold"><?= lang('Admin.enc.short') ?></b></span>
      <span class="shrink-0 text-[12px] font-medium text-alert underline underline-offset-2"><?= lang('Admin.enc.howToFix') ?></span>
    </summary>
    <p class="pb-2.5 pl-6 text-muted"><?= lang('Admin.enc.setKey') ?> <?= $encFix ?></p>
  </details>
  <?php endif ?>
  <?php elseif ($plaintextSecrets = \App\Libraries\Settings::plaintextSecrets()): ?>
  <div class="mb-4 rounded-xl border border-line bg-canvas px-4 py-3 text-[13px] text-muted">
    <?= str_replace('{list}', '<span class="font-mono text-[12px]">' . esc(implode(', ', $plaintextSecrets)) . '</span>', esc(lang('Admin.enc.plaintext', ['{list}']))) ?>
  </div>
  <?php endif ?>

  <div class="grid lg:grid-cols-[210px_minmax(0,1fr)] gap-4 items-start">
    <?php // Below lg: one labelled select. data-autosubmit (app.js) submits the GET form; the controller turns ?tab= into the tab URL. ?>
    <form method="get" action="<?= site_url('app/admin') ?>" class="lg:hidden flex items-center gap-2">
      <label for="adminSection" class="text-[13px] font-medium text-ink-500 shrink-0"><?= lang('Admin.page.section') ?></label>
      <select id="adminSection" name="tab" data-autosubmit class="flex-1 min-w-0 h-9 px-2.5 rounded-lg border border-line bg-white text-[13px] text-ink">
        <?php foreach ($navGroups as $heading => $items): ?>
        <optgroup label="<?= esc($heading, 'attr') ?>">
          <?php foreach ($items as [$id, $label]): ?>
          <option value="<?= esc($id, 'attr') ?>" <?= $tab === $id ? 'selected' : '' ?>><?= $label ?></option>
          <?php endforeach ?>
        </optgroup>
        <?php endforeach ?>
      </select>
      <noscript><?= th_btn(esc(lang('Admin.page.go')), 'type="submit"', 'ghost', '', 'md') ?></noscript>
    </form>

    <nav aria-label="<?= esc(lang('Admin.page.sections'), 'attr') ?>"class="hidden lg:block lg:sticky lg:top-5 lg:max-h-[calc(100vh-6rem)] lg:overflow-y-auto bg-white border border-line rounded-xl shadow-card">
      <div class="p-2 space-y-2">
        <?php foreach ($navGroups as $heading => $items): ?>
        <div>
          <div class="px-2.5 pt-1.5 pb-1 text-[11px] font-semibold uppercase tracking-[.09em] text-faint"><?= esc($heading) ?></div>
          <?php foreach ($items as $tabDef): [$id, $label, $ic] = $tabDef; $on = $tab === $id; ?>
          <a href="<?= site_url('app/admin/' . $id) ?>"<?= $on ? ' aria-current="page"' : '' ?> class="w-full flex items-center gap-2.5 h-8 px-2.5 rounded-lg text-[13px] font-medium transition
            <?= $on ? 'bg-emphasis text-on-emphasis' : 'text-muted hover:bg-canvas hover:text-ink' ?>">
            <span class="shrink-0 <?= $on ? 'text-on-emphasis opacity-70' : 'text-faint' ?>"><?= th_icon($ic, 'w-4 h-4') ?></span><span class="truncate"><?= $label ?></span></a>
          <?php endforeach ?>
        </div>
        <?php endforeach ?>
      </div>
    </nav>

    <div class="min-w-0">
      <?php if ($tab === 'agents'): ?>
      <?= th_card(
          th_card_head(esc(lang('Admin.agents.title')), th_btn(esc(lang('Admin.agents.invite')), 'data-modal="addAgent"', 'brand', 'plus'))
          . th_table(th_table_head([[esc(lang('Admin.agents.col.agent')), 'flex-1'], [esc(lang('Admin.agents.col.role')), 'w-[130px]'], [esc(lang('Admin.agents.col.group')), 'w-[160px]'], [esc(lang('Admin.agents.col.tickets')), 'w-[70px] text-right'], ['', 'w-[96px]'], [esc(lang('Admin.col.active')), 'w-[60px] text-right']]),
            implode('', array_map(function ($a) use ($openByAgent, $groups, $me) {
              $self  = (int) $a['id'] === (int) $me['id'];
              $gname = '—';
              foreach ($groups as $g) {
                  if ((int) $g['id'] === (int) $a['group_id']) {
                      $gname = $g['name'];
                  }
              }

              return '<div role="row" class="flex flex-wrap md:flex-nowrap items-center gap-3 px-4 py-2.5 border-b border-line last:border-0">'
                  . '<span role="cell" class="flex items-center gap-2.5 flex-1 min-w-0">' . th_avatar($a, 30)
                  . '<span class="min-w-0"><span class="block text-[13px] font-medium text-ink truncate">' . esc($a['name']) . '</span>'
                  . '<span class="block text-[12px] text-faint truncate">' . esc($a['email']) . '</span></span></span>'
                  . '<span role="cell" class="w-[130px] text-[13px] ' . ($a['role'] === 'Administrator' ? 'text-brand font-medium' : 'text-muted') . '">' . esc(th_t('Common.role.' . $a['role'], $a['role'])) . '</span>'
                  . '<span role="cell" class="w-[160px] text-[13px] text-muted truncate">' . esc($gname) . '</span>'
                  . '<span role="cell" class="w-[70px] text-right font-mono text-[12px] text-muted">' . ($openByAgent[(int) $a['id']] ?? 0) . '</span>'
                  . '<span role="cell" class="w-[96px] flex justify-end">' . th_btn(esc(lang('Common.btn.edit')), 'data-modal="editAgent-' . $a['id'] . '" aria-label="' . esc(lang('Admin.editNamed', [$a['name']]), 'attr') . '"', 'ghost', 'edit') . '</span>'
                  . '<span role="cell" class="w-[60px] flex justify-end">' . th_toggle(
                      (bool) $a['active'], site_url('app/admin/toggle/agent/' . $a['id']), lang('Admin.activeNamed', [$a['name']]),
                      lang('Admin.agents.deactivateConfirm', [$a['name']]),
                      $self, lang('Admin.agents.cantDeactivateSelf')
                  ) . '</span>'
                  . '</div>';
          }, $agents)), lang('Admin.agents.title'))
      ) ?>

      <?php elseif ($tab === 'people'): ?>
      <?= th_card(
          th_card_head(esc(lang('Admin.people.title')), th_btn(esc(lang('Admin.people.add')), 'data-modal="addPerson"', 'brand', 'plus'))
          . th_table(th_table_head([[esc(lang('Admin.people.col.person')), 'flex-1'], [esc(lang('Admin.people.col.org')), 'w-[140px]'], [esc(lang('Admin.people.col.dept')), 'w-[120px]'], [esc(lang('Admin.people.col.site')), 'w-[110px]'], [esc(lang('Admin.people.col.phone')), 'w-[140px]'], [esc(lang('Admin.col.active')), 'w-[130px] text-right']]),
            implode('', array_map(static function ($u) use ($orgsById) {
              return '<div role="row" class="flex flex-wrap md:flex-nowrap items-center gap-3 px-4 py-2.5 border-b border-line last:border-0">'
                  . '<span role="cell" class="flex items-center gap-2.5 flex-1 min-w-0">' . th_avatar($u, 30)
                  . '<span class="min-w-0"><span class="block text-[13px] font-medium text-ink truncate">' . esc($u['name']) . '</span>'
                  . '<span class="block text-[12px] text-faint truncate">' . esc($u['email']) . '</span></span></span>'
                  . '<span role="cell" class="w-[140px] text-[13px] text-muted truncate">' . esc($orgsById[(int) ($u['org_id'] ?? 0)]['name'] ?? '—') . '</span>'
                  . '<span role="cell" class="w-[120px] text-[13px] text-muted truncate">' . esc($u['dept'] ?? '—') . '</span>'
                  . '<span role="cell" class="w-[110px] text-[13px] text-muted truncate">' . esc($u['site'] ?? '—') . '</span>'
                  . '<span role="cell" class="w-[140px] font-mono text-[12px] text-muted truncate">' . esc($u['phone'] ?? '—') . '</span>'
                  . '<span role="cell" class="w-[130px] flex items-center justify-end gap-2">'
                  . th_btn(esc(lang('Common.btn.edit')), 'data-modal="editPerson-' . $u['id'] . '" aria-label="' . esc(lang('Admin.editNamed', [$u['name']]), 'attr') . '"', 'ghost', 'edit')
                  . th_toggle(
                      (bool) $u['active'], site_url('app/admin/toggle/agent/' . $u['id']), lang('Admin.activeNamed', [$u['name']]),
                      lang('Admin.agents.deactivateConfirm', [$u['name']])
                  ) . '</span>'
                  . '</div>';
          }, $requesters)), lang('Admin.people.title'))
      ) ?>

      <?php elseif ($tab === 'groups'): ?>
      <?= th_card(
          th_card_head(esc(lang('Admin.groups.title')), th_btn(esc(lang('Admin.groups.new')), 'data-modal="addGroup"', 'brand', 'plus'))
          . implode('', array_map(function ($g) use ($groupMembers, $hoursById, $openByGroup) {
              $members = $groupMembers[(int) $g['id']] ?? [];
              $avatars = implode('', array_map(static fn ($m) => th_avatar($m, 26, 'ring-2 ring-white'), $members));
              $open    = $openByGroup[(int) $g['id']] ?? 0;
              // A queue with nobody active still collects routed tickets, and its
              // SLA warnings have no one to reach. Say so where groups are managed.
              $unstaffed = ! $members
                  ? '<span class="inline-flex items-center gap-1 h-[20px] px-1.5 rounded-sm border text-[11px] font-semibold bg-alert-50 text-alert border-alert-100" title="' . esc(lang('Admin.groups.unstaffedTitle'), 'attr') . '">' . th_icon('warn', 'w-3 h-3') . esc(lang('Admin.groups.unstaffed')) . '</span>'
                  : '';

              return '<div class="flex flex-wrap items-center gap-3 px-4 py-3 border-b border-line last:border-0">'
                  . '<div class="min-w-0 flex-1"><div class="flex items-center gap-2 text-[13px] font-medium text-ink">' . esc($g['name']) . $unstaffed . '</div>'
                  . '<div class="text-[12px] text-muted">' . esc($g['description']) . '</div></div>'
                  . '<div class="flex -space-x-1.5">' . ($avatars ?: '<span class="text-[12px] text-faint italic">' . esc(lang('Admin.groups.noAgents')) . '</span>') . '</div>'
                  . '<span class="text-[12px] text-muted w-[170px]">' . esc($hoursById[(int) $g['hours_id']]['name'] ?? '—') . '</span>'
                  . '<span class="font-mono text-[12px] w-[60px] text-right ' . ($unstaffed && $open ? 'text-alert font-semibold' : 'text-muted') . '">' . esc(lang('Admin.groups.open', [$open])) . '</span>'
                  . th_btn(esc(lang('Common.btn.edit')), 'data-modal="editGroup-' . $g['id'] . '" aria-label="' . esc(lang('Admin.editNamed', [$g['name']]), 'attr') . '"', 'ghost', 'edit')
                  . '</div>';
          }, $groups))
      ) ?>

      <?php elseif ($tab === 'routing'): ?>
      <?= th_card(
          th_card_head(esc(lang('Admin.routing.title')), th_btn(esc(lang('Admin.routing.new')), 'data-modal="addRoute"', 'brand', 'plus'))
          . '<div class="px-4 py-2.5 bg-canvas border-b border-line text-[12px] text-muted">' . esc(lang('Admin.routing.intro')) . '</div>'
          . th_table(th_table_head([['#', 'w-[36px]'], [esc(lang('Admin.routing.col.when')), 'flex-1'], [esc(lang('Admin.routing.col.routeTo')), 'w-[180px]'], [esc(lang('Admin.routing.col.sets')), 'w-[150px]'], [esc(lang('Admin.col.on')), 'w-[130px] text-right']]),
              implode('', array_map(static function ($r) use ($groupsById, $users, $groupMembers) {
                  $sets = [];
                  if ($r['priority']) {
                      $sets[] = lang('Admin.routing.setsPriority', [th_t('Common.priority.' . $r['priority'], $r['priority'])]);
                  }
                  if ($r['agent_id']) {
                      $sets[] = lang('Admin.routing.setsAssign', [explode(' ', $users[(int) $r['agent_id']]['name'] ?? '?')[0]]);
                  }
                  $matchType = th_t('Admin.routing.matchType.' . $r['match_type'], $r['match_type']);

                  return '<div role="row" class="flex flex-wrap md:flex-nowrap items-center gap-3 px-4 py-2.5 border-b border-line last:border-0">'
                      . '<span role="cell" class="w-[36px] font-mono text-[12px] text-faint">' . (int) $r['position'] . '</span>'
                      . '<span role="cell" class="flex-1 min-w-0 text-[13px] text-ink"><span class="font-mono text-[11px] text-faint uppercase">' . esc($matchType) . '</span> '
                      . '<span class="font-medium">' . esc(lang('Admin.quoted', [$r['match_value']])) . '</span></span>'
                      // Routing into a queue with nobody active silently strands tickets.
                      . '<span role="cell" class="w-[180px] text-[13px] truncate ' . (empty($groupMembers[(int) $r['group_id']]) ? 'text-alert font-medium' : 'text-ink-500') . '">'
                      . esc($groupsById[(int) $r['group_id']]['name'] ?? '?')
                      . (empty($groupMembers[(int) $r['group_id']]) ? ' <span title="' . esc(lang('Admin.routing.noAgentTitle'), 'attr') . '">' . th_icon('warn', 'w-3 h-3 inline -mt-0.5') . '</span>' : '')
                      . '</span>'
                      . '<span role="cell" class="w-[150px] text-[12px] text-muted truncate">' . ($sets ? esc(implode(' · ', $sets)) : '—') . '</span>'
                      . '<span role="cell" class="w-[130px] flex items-center justify-end gap-2">'
                      . th_btn(esc(lang('Common.btn.edit')), 'data-modal="editRoute-' . $r['id'] . '" aria-label="' . esc(lang('Admin.routing.editNamed', [$r['match_value']]), 'attr') . '"', 'ghost', 'edit')
                      . th_toggle((bool) $r['active'], site_url('app/admin/toggle/route/' . $r['id']), lang('Admin.routing.activeNamed', [$matchType, $r['match_value']])) . '</span>'
                      . '</div>';
              }, $routes)), lang('Admin.routing.title'), th_empty('branch', lang('Admin.routing.emptyTitle'), lang('Admin.routing.emptyBody')))
      ) ?>
      <form method="post" action="<?= site_url('app/admin/routing/default') ?>" class="mt-3">
        <?= csrf_field() ?>
        <?= th_card('<div class="flex flex-wrap items-center gap-3 p-4">'
            . '<span class="w-8 h-8 rounded-lg bg-canvas border border-line grid place-items-center text-muted">' . th_icon('inbox', 'w-4 h-4') . '</span>'
            . '<div class="flex-1 min-w-[220px]"><div class="text-[13px] font-medium text-ink">' . esc(lang('Admin.routing.fallback')) . '</div>'
            . '<div class="text-[12px] text-muted">' . esc(lang('Admin.routing.fallbackHint')) . '</div></div>'
            . th_select('default_group_id', $settings['default_group_id'] ?? '1', array_map(static fn ($g) => [$g['id'], $g['name']], $groups), '', lang('Admin.routing.fallback'))
            . th_btn(esc(lang('Common.btn.save')), 'type="submit"', 'brand')
            . '</div>'
            . '<div class="flex flex-wrap items-center gap-3 p-4 border-t border-line">'
            . '<span class="w-8 h-8 rounded-lg bg-canvas border border-line grid place-items-center text-muted">' . th_icon('users', 'w-4 h-4') . '</span>'
            . '<div class="flex-1 min-w-[220px]"><div class="text-[13px] font-medium text-ink">' . esc(lang('Admin.routing.balance')) . '</div>'
            . '<div class="text-[12px] text-muted">' . esc(lang('Admin.routing.balanceHint')) . '</div></div>'
            . '<label class="inline-flex items-center gap-2 text-[13px] text-ink-500">'
            . '<input type="checkbox" name="auto_assign" value="1" ' . (($settings['auto_assign'] ?? '0') === '1' ? 'checked' : '') . ' class="w-[15px] h-[15px] rounded-sm border-line">'
            . esc(lang('Admin.state.enabled')) . '<span class="sr-only">' . esc(lang('Admin.routing.balanceSr')) . '</span></label>'
            . '</div>') ?>
      </form>

      <?php elseif ($tab === 'sla'): ?>
      <?= th_card(
          th_card_head(esc(lang('Admin.sla.title')), th_btn(esc(lang('Admin.sla.new')), 'data-modal="addSla"', 'brand', 'plus'))
          . th_table(th_table_head([[esc(lang('Admin.sla.col.policy')), 'flex-1'], [esc(lang('Admin.sla.firstResponse')), 'w-[120px]'], [esc(lang('Admin.sla.resolution')), 'w-[110px]'], [esc(lang('Admin.sla.clock')), 'w-[130px]'], ['', 'w-[96px]'], [esc(lang('Admin.col.on')), 'w-[60px] text-right']]),
            implode('', array_map(static function ($s) {
              return '<div role="row" class="flex flex-wrap md:flex-nowrap items-center gap-3 px-4 py-2.5 border-b border-line last:border-0">'
                  . '<div role="cell" class="flex-1 min-w-0"><div class="text-[13px] font-medium text-ink">' . esc($s['name']) . '</div>'
                  . '<div class="text-[12px] text-faint">' . (! empty($s['priority']) ? esc(lang('Admin.sla.priorityPrefix', [th_t('Common.priority.' . $s['priority'], $s['priority'])])) . ' · ' : '') . esc($s['escalation']) . '</div></div>'
                  . '<span role="cell" class="w-[120px] font-mono text-[13px] text-ink-500">' . esc($s['first_response']) . '</span>'
                  . '<span role="cell" class="w-[110px] font-mono text-[13px] text-ink-500">' . esc($s['resolution']) . '</span>'
                  . '<span role="cell" class="w-[130px] text-[13px] text-muted">' . esc(th_t('Admin.sla.clockValue.' . $s['hours'], $s['hours'])) . '</span>'
                  . '<span role="cell" class="w-[96px] flex justify-end">' . th_btn(esc(lang('Common.btn.edit')), 'data-modal="editSla-' . $s['id'] . '" aria-label="' . esc(lang('Admin.editNamed', [$s['name']]), 'attr') . '"', 'ghost', 'edit') . '</span>'
                  . '<span role="cell" class="w-[60px] flex justify-end">' . th_toggle((bool) $s['active'], site_url('app/admin/toggle/sla/' . $s['id']), lang('Admin.activeNamed', [$s['name']])) . '</span>'
                  . '</div>';
          }, $slas)), lang('Admin.sla.title'))
      ) ?>

      <?php elseif ($tab === 'hours'): ?>
      <?= th_card(
          th_card_head(esc(lang('Admin.hours.title')), th_btn(esc(lang('Admin.hours.add')), 'data-modal="addHours"', 'brand', 'plus'))
          . implode('', array_map(static function ($h) {
              return '<div class="flex flex-wrap items-center gap-3 px-4 py-3 border-b border-line last:border-0">'
                  . '<div class="flex-1 min-w-0"><div class="text-[13px] font-medium text-ink">' . esc($h['name']) . '</div>'
                  . '<div class="text-[12px] text-muted font-mono">' . esc($h['tz']) . '</div></div>'
                  . '<span class="text-[13px] text-muted w-[110px]">' . esc($h['days']) . '</span>'
                  . '<span class="font-mono text-[13px] text-ink-500 w-[130px]">' . esc($h['time_range']) . '</span>'
                  . '<span class="text-[13px] text-muted w-[160px]">' . esc($h['holidays']) . '</span>'
                  . th_btn(esc(lang('Common.btn.edit')), 'data-modal="editHours-' . $h['id'] . '" aria-label="' . esc(lang('Admin.editNamed', [$h['name']]), 'attr') . '"', 'ghost', 'edit')
                  . '</div>';
          }, $hours))
      ) ?>
      <form method="post" action="<?= site_url('app/admin/timezone') ?>" class="mt-3">
        <?= csrf_field() ?>
        <?= th_card('<div class="flex flex-wrap items-center gap-3 p-4">'
            . '<span class="w-8 h-8 rounded-lg bg-canvas border border-line grid place-items-center text-muted">' . th_icon('clock', 'w-4 h-4') . '</span>'
            . '<div class="flex-1 min-w-[220px]"><div class="text-[13px] font-medium text-ink">' . esc(lang('Admin.hours.timezone')) . '</div>'
            . '<div class="text-[12px] text-muted">' . esc(lang('Admin.hours.timezoneHint')) . '</div></div>'
            . th_select('app_timezone', $settings['app_timezone'] ?? 'UTC', array_map(static fn ($z) => [$z, $z],
                ['UTC', 'America/Toronto', 'America/Vancouver', 'America/Winnipeg', 'America/Halifax', 'America/New_York', 'America/Chicago', 'America/Denver', 'America/Los_Angeles', 'Europe/London', 'Europe/Amsterdam', 'Europe/Paris', 'Asia/Tokyo', 'Australia/Sydney']), '', lang('Admin.hours.timezone'))
            . th_btn(esc(lang('Common.btn.save')), 'type="submit"', 'brand')
            . '</div>') ?>
      </form>
      <form method="post" action="<?= site_url('app/admin/locale') ?>" class="mt-3">
        <?= csrf_field() ?>
        <?= th_card('<div class="flex flex-wrap items-center gap-3 p-4">'
            . '<span class="w-8 h-8 rounded-lg bg-canvas border border-line grid place-items-center text-muted">' . th_icon('tz', 'w-4 h-4') . '</span>'
            . '<div class="flex-1 min-w-[220px]"><div class="text-[13px] font-medium text-ink">' . esc(lang('Admin.hours.language')) . '</div>'
            . '<div class="text-[12px] text-muted">' . esc(lang('Admin.hours.languageHint')) . '</div></div>'
            . th_select('app_locale', $settings['app_locale'] ?? 'en', [['en', lang('Common.lang.en')], ['fr', lang('Common.lang.fr')]], '', lang('Admin.hours.language'))
            . th_btn(esc(lang('Common.btn.save')), 'type="submit"', 'brand')
            . '</div>') ?>
      </form>

      <?php elseif ($tab === 'rules'): ?>
      <form method="post" action="<?= site_url('app/admin/rules/run') ?>" class="mb-3">
        <?= csrf_field() ?>
        <?= th_card('<div class="flex flex-wrap items-center gap-3 p-4">'
            . '<span class="w-8 h-8 rounded-lg bg-canvas border border-line grid place-items-center text-signal-text">' . th_icon('play', 'w-4 h-4') . '</span>'
            . '<div class="flex-1 min-w-[220px]"><div class="text-[13px] font-medium text-ink">' . esc(lang('Admin.rules.runner')) . '</div>'
            . '<div class="text-[12px] text-muted">' . $tx('Admin.rules.runnerHint', ['<code class="font-mono text-[12px] bg-canvas border border-line rounded-sm px-1.5 py-0.5">php spark tickets:cron</code>']) . '</div></div>'
            . th_btn(esc(lang('Admin.rules.runNow')), 'type="submit"', 'brand', 'zap')
            . '</div>') ?>
      </form>
      <?php
        $groupName = static fn ($id) => $groupsById[(int) $id]['name'] ?? '?';
        $agentName = static fn ($id) => $users[(int) $id]['name'] ?? '?';
        $condSummary = static function ($r) use ($opLabels, $fieldLabels) {
            $parts = array_map(
                static fn ($c) => lang('Admin.rules.condition', [$fieldLabels[$c['field']] ?? $c['field'], $opLabels[$c['op']] ?? $c['op'], (string) $c['value']]),
                json_decode($r['conditions'] ?? '[]', true) ?: []
            );

            return $parts ? implode(' · ', array_map('esc', $parts)) : esc(lang('Admin.rules.always'));
        };
        $templateName = static function ($id) use ($templates) {
            foreach ($templates as $t) {
                if ((int) $t['id'] === (int) $id) {
                    return $t['name'];
                }
            }

            return '?';
        };
        $actSummary = static function ($r) use ($groupName, $agentName, $templateName) {
            $parts = [];
            foreach (json_decode($r['actions'] ?? '[]', true) ?: [] as $a) {
                $parts[] = match ($a['type']) {
                    'set_status'      => lang('Admin.rules.summary.set_status', [th_t('Common.status.' . $a['value'], (string) $a['value'])]),
                    'set_priority'    => lang('Admin.rules.summary.set_priority', [th_t('Common.priority.' . $a['value'], (string) $a['value'])]),
                    'move_group'      => lang('Admin.rules.summary.move_group', [$groupName($a['value'])]),
                    'assign_agent'    => lang('Admin.rules.summary.assign_agent', [$agentName($a['value'])]),
                    'add_tag'         => lang('Admin.rules.summary.add_tag', [(string) $a['value']]),
                    'escalate'        => lang('Admin.rules.summary.escalate'),
                    'add_note'        => lang('Admin.rules.summary.add_note'),
                    'email_requester' => lang('Admin.rules.summary.email_requester'),
                    'email_agent'     => lang('Admin.rules.summary.email_agent'),
                    'email_template'  => lang('Admin.rules.summary.email_template', [$templateName($a['value'])]),
                    default           => $a['type'],
                };
            }

            return implode(', ', array_map('esc', $parts));
        };
        echo th_card(
            th_card_head(esc(lang('Admin.rules.title')), th_btn(esc(lang('Admin.rules.new')), 'data-modal="addRule"', 'brand', 'plus'))
            . implode('', array_map(static function ($r) use ($condSummary, $actSummary) {
                // Name and summary take the slack (truncate / wrap); the count, Edit and switch never shrink.
                return '<div class="flex flex-wrap sm:flex-nowrap items-start gap-3 px-4 py-3 border-b border-line last:border-0">'
                    . '<span class="w-7 h-7 rounded-lg bg-canvas border border-line grid place-items-center text-signal-text shrink-0 mt-0.5">' . th_icon('zap', 'w-3.5 h-3.5') . '</span>'
                    . '<div class="flex-1 min-w-0 basis-[calc(100%-2.5rem)] sm:basis-auto"><div class="text-[13px] font-medium text-ink truncate" title="' . esc($r['name'], 'attr') . '">' . esc($r['name']) . '</div>'
                    . '<div class="text-[12px] text-muted mt-0.5 leading-relaxed break-words">'
                    . '<span class="font-mono text-[11px] text-faint uppercase">' . esc(lang('Admin.rules.when')) . '</span> ' . esc(th_t('Admin.rules.event.' . $r['when_event'], (string) $r['when_event']))
                    . ' <span class="font-mono text-[11px] text-faint uppercase ml-1.5">' . esc(lang('Admin.rules.if')) . '</span> ' . $condSummary($r)
                    . ' <span class="font-mono text-[11px] text-faint uppercase ml-1.5">' . esc(lang('Admin.rules.then')) . '</span> <span class="text-ink-500 font-medium">' . $actSummary($r) . '</span></div></div>'
                    . '<div class="flex items-center gap-3 shrink-0 ml-auto">'
                    . '<span class="font-mono text-[12px] text-faint text-right whitespace-nowrap">' . esc(lang('Admin.rules.runs', [(int) $r['runs']])) . '</span>'
                    . th_btn(esc(lang('Common.btn.edit')), 'data-modal="editRule-' . $r['id'] . '" aria-label="' . esc(lang('Admin.editNamed', [$r['name']]), 'attr') . '"', 'ghost', 'edit')
                    . th_toggle((bool) $r['active'], site_url('app/admin/toggle/rule/' . $r['id']), lang('Admin.activeNamed', [$r['name']]))
                    . '</div></div>';
            }, $rules))
        );

        // Unified execution log — routing decisions and automation runs.
        $logRows = '';
        foreach ($autoLog as $row) {
            $chip = $row['kind'] === 'routing'
                ? '<span class="inline-flex items-center h-[18px] px-1.5 rounded-sm bg-violet-50 text-violet text-[11px] font-bold uppercase tracking-wide">' . esc(lang('Admin.rules.log.routing')) . '</span>'
                : '<span class="inline-flex items-center h-[18px] px-1.5 rounded-sm bg-signal-50 text-signal-text text-[11px] font-bold uppercase tracking-wide">' . esc(lang('Admin.rules.log.rule')) . '</span>';
            $logRows .= '<div class="flex flex-wrap md:flex-nowrap items-center gap-3 px-4 py-2 border-b border-line last:border-0">'
                . '<span class="w-[130px] font-mono text-[12px] text-muted shrink-0">' . th_date($row['created_at']) . '</span>'
                . '<span class="shrink-0 w-[64px]">' . $chip . '</span>'
                . '<a href="' . site_url('app/tickets/' . $row['ticket_code']) . '" class="font-mono text-[12px] text-brand hover:underline shrink-0 w-[76px]">' . esc($row['ticket_code']) . '</a>'
                . '<span class="text-[13px] text-ink font-medium truncate max-w-[260px]">' . esc($row['rule_name']) . '</span>'
                . '<span class="flex-1 min-w-0 text-[13px] text-muted truncate">→ ' . esc($row['summary']) . '</span>'
                . '<span class="text-[11px] text-faint shrink-0 hidden lg:block">' . esc(th_t('Admin.rules.event.' . $row['trigger_event'], (string) $row['trigger_event'])) . '</span>'
                . '</div>';
        }
        if (! $logRows) {
            $logRows = ($logFilters['log_kind'] ?? '') !== '' || ($logFilters['log_q'] ?? '') !== ''
                ? th_empty('zap', lang('Admin.rules.log.noMatchTitle'), lang('Admin.rules.log.noMatchBody'))
                : th_empty('zap', lang('Admin.rules.log.emptyTitle'), lang('Admin.rules.log.emptyBody'));
        }

        $logFilterBar = '<form method="get" action="' . site_url('app/admin/rules') . '" class="flex flex-wrap items-center gap-2 p-3 border-b border-line">'
            . '<div class="relative flex-1 min-w-[200px]">'
            . '<span class="absolute left-2.5 top-1/2 -translate-y-1/2 text-faint">' . th_icon('search', 'w-4 h-4') . '</span>'
            . '<input name="log_q" aria-label="' . esc(lang('Admin.rules.log.search'), 'attr') . '" value="' . esc($logFilters['log_q'] ?? '', 'attr') . '" placeholder="' . esc(lang('Admin.rules.log.searchPlaceholder'), 'attr') . '"'
            . ' class="w-full h-8 pl-8 pr-3 rounded-lg border border-line bg-white text-[13px] placeholder:text-faint"></div>'
            . th_select('log_kind', $logFilters['log_kind'] ?? '', [['', lang('Admin.rules.log.everything')], ['routing', lang('Admin.rules.log.routingOnly')], ['automation', lang('Admin.rules.log.rulesOnly')]], 'data-autosubmit', lang('Admin.rules.log.eventType'))
            . th_select('log_sort', $logFilters['log_sort'] ?? 'desc', [['desc', lang('Admin.rules.log.newest')], ['asc', lang('Admin.rules.log.oldest')]], 'data-autosubmit', lang('Admin.rules.log.sort'))
            . '</form>';

        echo '<div class="mt-3">' . th_card(
            th_card_head(esc(lang('Admin.rules.log.title')), '<span class="text-muted">' . $tx('Admin.rules.log.count', ['num' => '<span class="font-mono">' . (int) $logTotal . '</span>'], ['n' => (int) $logTotal]) . '</span>')
            . $logFilterBar
            . $logRows
            . th_pager($logTotal, $logPage, $logPerPage, site_url('app/admin/rules'), array_filter($logFilters))
        ) . '</div>';
      ?>

      <?php elseif ($tab === 'fields'): ?>
      <?= th_card(
          th_card_head(esc(lang('Admin.fields.title')), th_btn(esc(lang('Admin.fields.add')), 'data-modal="addField"', 'brand', 'plus'))
          . th_table(th_table_head([[esc(lang('Admin.fields.col.field')), 'flex-1'], [esc(lang('Admin.fields.type')), 'w-[120px]'], [esc(lang('Admin.fields.required')), 'w-[90px]'], [esc(lang('Admin.fields.col.agents')), 'w-[80px]'], [esc(lang('Admin.fields.col.portal')), 'w-[80px]'], ['', 'w-[96px]']]),
            implode('', array_map(static function ($f) {
              return '<div role="row" class="flex flex-wrap md:flex-nowrap items-center gap-3 px-4 py-2.5 border-b border-line last:border-0">'
                  . '<span role="cell" class="flex-1 text-[13px] font-medium text-ink">' . esc($f['label']) . '</span>'
                  . '<span role="cell" class="w-[120px] text-[13px] text-muted">' . esc(th_t('Admin.fields.types.' . $f['type'], (string) $f['type'])) . '</span>'
                  . '<span role="cell" class="w-[90px] text-[13px] ' . ($f['required'] ? 'text-ink' : 'text-faint') . '">' . esc($f['required'] ? lang('Admin.fields.required') : lang('Admin.fields.optional')) . '</span>'
                  . '<span role="cell" class="w-[80px] text-brand">' . ($f['agents'] ? th_icon('check', 'w-4 h-4') . '<span class="sr-only">' . esc(lang('Admin.fields.shownAgents')) . '</span>' : '') . '</span>'
                  . '<span role="cell" class="w-[80px] text-brand">' . ($f['portal'] ? th_icon('check', 'w-4 h-4') . '<span class="sr-only">' . esc(lang('Admin.fields.shownPortal')) . '</span>' : '') . '</span>'
                  . '<span role="cell" class="w-[96px] flex justify-end">' . th_btn(esc(lang('Common.btn.edit')), 'data-modal="editField-' . $f['id'] . '" aria-label="' . esc(lang('Admin.editNamed', [$f['label']]), 'attr') . '"', 'ghost', 'edit') . '</span>'
                  . '</div>';
          }, $fields)), lang('Admin.fields.title'))
      ) ?>

      <?php elseif ($tab === 'email'): ?>
      <?php if (! $mailConfigured): ?>
      <div class="mb-3 flex items-start gap-2.5 rounded-xl border border-signal-100 bg-signal-50 p-3.5 text-[13px] text-signal-text">
        <?= th_icon('warn', 'w-4 h-4 mt-0.5 shrink-0') ?>
        <span><?= $tx('Admin.email.sendingOff', ['<a href="' . site_url('app/admin/mail') . '" class="font-semibold underline">' . esc(lang('Admin.tab.mail')) . '</a>']) ?></span>
      </div>
      <?php endif ?>
      <?= th_card(
          th_card_head(esc(lang('Admin.email.title')))
          . implode('', array_map(static function ($t) {
              return '<div class="flex flex-wrap items-center gap-3 px-4 py-3 border-b border-line last:border-0">'
                  . '<span class="w-7 h-7 rounded-lg bg-canvas border border-line grid place-items-center text-muted shrink-0">' . th_icon('mail', 'w-3.5 h-3.5') . '</span>'
                  . '<div class="flex-1 min-w-0"><div class="text-[13px] font-medium text-ink">' . esc($t['name']) . '</div>'
                  . '<div class="font-mono text-[12px] text-faint truncate">' . esc($t['subject']) . '</div></div>'
                  . '<span class="text-[13px] text-muted w-[150px]">' . esc(th_t('Admin.email.trigger.' . $t['trigger_event'], (string) $t['trigger_event'])) . '</span>'
                  . '<span class="text-[13px] text-muted w-[90px]">' . esc(lang('Admin.email.to', [th_t('Admin.email.recipient.' . $t['recipient'], (string) $t['recipient'])])) . '</span>'
                  . th_btn(esc(lang('Common.btn.edit')), 'data-modal="editTemplate-' . $t['id'] . '" aria-label="' . esc(lang('Admin.editNamed', [$t['name']]), 'attr') . '"', 'ghost', 'edit')
                  . th_toggle((bool) $t['active'], site_url('app/admin/toggle/template/' . $t['id']), lang('Admin.activeNamed', [$t['name']]))
                  . '</div>';
          }, $templates))
      ) ?>

      <?php elseif ($tab === 'mail'): ?>
      <?php
        $mailViaGraph  = \App\Libraries\Mailer::transportFor($settings) === 'graph';
        $mailSsoCreds  = ($settings['azure_tenant_id'] ?? '') !== '' && ($settings['azure_client_id'] ?? '') !== '' && ($settings['azure_client_secret'] ?? '') !== '';
        $mailCode      = static fn (string $s): string => '<code class="font-mono text-[12px] bg-white border border-line rounded-sm px-1.5 py-0.5">' . esc($s) . '</code>';
        $mailRadio     = static fn (string $value, bool $checked, string $title, string $hint): string =>
            '<label class="flex items-start gap-2.5 rounded-lg border border-line bg-white p-3 cursor-pointer">'
            . '<input type="radio" name="mail_transport" value="' . $value . '"' . ($checked ? ' checked' : '') . ' class="mt-0.5 w-[15px] h-[15px] border-line">'
            . '<span><span class="block text-[13px] font-medium text-ink">' . $title . '</span>'
            . '<span class="block text-[12px] text-muted">' . $hint . '</span></span></label>';
      ?>
      <form method="post" action="<?= site_url('app/admin/mail') ?>">
        <?= csrf_field() ?>
        <?= th_card(
            th_card_head(esc(lang('Admin.mail.title')), '<span class="' . ($mailConfigured ? 'text-brand' : 'text-faint') . ' font-semibold">' . esc($mailConfigured ? lang('Admin.mail.sendingOn') : lang('Admin.mail.sendingOff')) . '</span>')
            . '<div class="p-4 grid sm:grid-cols-2 gap-3.5">'

            . '<label class="sm:col-span-2 flex items-center gap-2.5 rounded-lg border border-line bg-canvas p-3 cursor-pointer">'
            . '<input type="checkbox" name="mail_enabled" value="1" ' . (($settings['mail_enabled'] ?? '0') === '1' ? 'checked' : '') . ' class="w-[15px] h-[15px] rounded-sm border-line">'
            . '<span class="text-[13px] font-medium text-ink">' . esc(lang('Admin.mail.enable')) . '</span>'
            . '<span class="text-[12px] text-muted">' . esc(lang('Admin.mail.enableHint')) . '</span></label>'

            . '<fieldset class="sm:col-span-2"><legend class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.mail.sendThrough')) . '</legend>'
            . '<div class="grid sm:grid-cols-2 gap-2.5">'
            . $mailRadio('smtp', ! $mailViaGraph, esc(lang('Admin.mail.smtp')), esc(lang('Admin.mail.smtpHint')))
            . $mailRadio('graph', $mailViaGraph, esc(lang('Admin.mail.graph')), esc(lang('Admin.mail.graphHint')))
            . '</div></fieldset>'

            . '<div data-mail-graph class="sm:col-span-2 rounded-lg border border-line bg-canvas p-3 text-[13px] text-ink-500 leading-relaxed"' . ($mailViaGraph ? '' : ' hidden') . '>'
            . $tx('Admin.mail.graphIntro', ['<b>' . esc(lang('Admin.mail.fromAddress')) . '</b>', '<a href="' . site_url('app/admin/sso') . '" class="font-semibold underline">' . esc(lang('Admin.tab.sso')) . '</a>'])
            . ($mailSsoCreds ? ' <span class="text-brand font-medium">' . esc(lang('Admin.mail.credsPresent')) . '</span>' : ' <span class="text-alert font-medium">' . esc(lang('Admin.mail.credsMissing')) . '</span>') . '.'
            . '<ol class="list-decimal ml-4 mt-1.5 space-y-1">'
            . '<li>' . $tx('Admin.mail.graphStep1', ['<b>' . esc(lang('Admin.mail.application')) . '</b>', $mailCode('Mail.Send')]) . '</li>'
            . '<li>' . esc(lang('Admin.mail.graphStep2')) . '</li>'
            . '<li>' . $tx('Admin.mail.graphStep3', ['<i>' . esc(lang('Admin.mail.any')) . '</i>', '<i>' . esc(lang('Admin.mail.accessPolicy')) . '</i>',
                $mailCode('New-ApplicationAccessPolicy -AppId <client id> -PolicyScopeGroupId servicedesk@yourcompany.com -AccessRight RestrictAccess')]) . '</li>'
            . '<li>' . esc(lang('Admin.mail.graphStep4')) . '</li>'
            . '</ol></div>'

            . '<div data-mail-smtp class="sm:col-span-2 grid sm:grid-cols-2 gap-3.5"' . ($mailViaGraph ? ' hidden' : '') . '>'
            . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.mail.smtpHost')) . '</span>'
            . '<input name="mail_host" value="' . esc($settings['mail_host'] ?? '', 'attr') . '" placeholder="smtp.office365.com" class="' . $inputCls . '"></label>'
            . '<div class="grid grid-cols-2 gap-3.5">'
            . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.mail.port')) . '</span>'
            . '<input name="mail_port" value="' . esc($settings['mail_port'] ?? '587', 'attr') . '" class="' . $inputCls . '"></label>'
            . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.mail.encryption')) . '</span>'
            . '<select name="mail_encryption" class="' . $inputCls . '">'
            . '<option value="tls"' . (($settings['mail_encryption'] ?? 'tls') === 'tls' ? ' selected' : '') . '>STARTTLS</option>'
            . '<option value="ssl"' . (($settings['mail_encryption'] ?? '') === 'ssl' ? ' selected' : '') . '>SSL</option>'
            . '<option value="none"' . (($settings['mail_encryption'] ?? '') === 'none' ? ' selected' : '') . '>' . esc(lang('Admin.mail.encNone')) . '</option>'
            . '</select></label></div>'

            . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.mail.username')) . '</span>'
            . '<input name="mail_username" value="' . esc($settings['mail_username'] ?? '', 'attr') . '" autocomplete="off" class="' . $inputCls . '"></label>'
            . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.mail.password')) . '</span>'
            . '<input name="mail_password" type="password" value="" placeholder="' . (($settings['mail_password'] ?? '') !== '' ? esc(lang('Admin.secretSaved'), 'attr') : '') . '" autocomplete="new-password" class="' . $inputCls . '"></label>'
            . '</div>'

            . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.mail.fromAddress')) . '</span>'
            . '<input name="mail_from_email" type="email" value="' . esc($settings['mail_from_email'] ?? '', 'attr') . '" class="' . $inputCls . '"></label>'
            . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.mail.fromName')) . '</span>'
            . '<input name="mail_from_name" value="' . esc($settings['mail_from_name'] ?? '', 'attr') . '" class="' . $inputCls . '"></label>'

            . '</div>'
            . '<div class="flex items-center gap-2 px-4 py-3.5 border-t border-line bg-canvas rounded-b-xl">'
            . '<span class="text-[12px] text-muted">' . esc(lang('Admin.mail.failures')) . '</span>'
            . '<div class="flex-1"></div>'
            . th_btn(esc(lang('Admin.saveSettings')), 'type="submit"', 'brand', '', 'md')
            . '</div>'
        ) ?>
      </form>
      <form method="post" action="<?= site_url('app/admin/mail/test') ?>" class="mt-3">
        <?= csrf_field() ?>
        <?= th_card('<div class="flex items-center gap-3 p-4">'
            . '<span class="w-8 h-8 rounded-lg bg-canvas border border-line grid place-items-center text-muted">' . th_icon('send', 'w-4 h-4') . '</span>'
            . '<div class="flex-1"><div class="text-[13px] font-medium text-ink">' . esc(lang('Admin.mail.test')) . '</div>'
            . '<div class="text-[12px] text-muted">' . esc(lang($mailViaGraph ? 'Admin.mail.testHintGraph' : 'Admin.mail.testHintSmtp', [$me['email']])) . '</div></div>'
            . th_btn(esc(lang('Admin.mail.sendTest')), 'type="submit"', 'ghost', 'send')
            . '</div>') ?>
      </form>
      <script src="<?= base_url('assets/js/mail-transport.js') ?>" defer></script>
      <?php
        $graphOn = ($settings['graph_inbound_enabled'] ?? '0') === '1';
        $ssoCredsPresent = ($settings['azure_tenant_id'] ?? '') !== '' && ($settings['azure_client_id'] ?? '') !== '' && ($settings['azure_client_secret'] ?? '') !== '';
      ?>
      <form method="post" action="<?= site_url('app/admin/graph') ?>" class="mt-3">
        <?= csrf_field() ?>
        <?= th_card(
            th_card_head(esc(lang('Admin.mail.graphInbox')), '<span class="' . ($graphOn ? 'text-brand' : 'text-faint') . ' font-semibold">' . esc($graphOn ? lang('Admin.state.enabled') : lang('Admin.state.disabled')) . '</span>')
            . '<div class="p-4 space-y-3">'
            . '<label class="flex items-center gap-2.5 rounded-lg border border-line bg-canvas p-3 cursor-pointer">'
            . '<input type="checkbox" name="graph_inbound_enabled" value="1" ' . ($graphOn ? 'checked' : '') . ' class="w-[15px] h-[15px] rounded-sm border-line">'
            . '<span class="text-[13px] font-medium text-ink">' . esc(lang('Admin.mail.graphPoll')) . '</span></label>'
            . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.mail.mailbox')) . '</span>'
            . '<input name="graph_mailbox" type="email" value="' . esc($settings['graph_mailbox'] ?? '', 'attr') . '" placeholder="servicedesk@yourcompany.com" class="' . $inputCls . '"></label>'
            . '<div class="rounded-lg border border-line bg-canvas p-3 text-[13px] text-ink-500 leading-relaxed">'
            . $tx('Admin.mail.usesSso', ['<a href="' . site_url('app/admin/sso') . '" class="font-semibold underline">' . esc(lang('Admin.tab.sso')) . '</a>'])
            . ($ssoCredsPresent ? ' <span class="text-brand font-medium">' . esc(lang('Admin.mail.credsPresent')) . '</span>' : ' <span class="text-alert font-medium">' . esc(lang('Admin.mail.credsMissing')) . '</span>') . '.'
            . '<ol class="list-decimal ml-4 mt-1.5 space-y-1">'
            . '<li>' . $tx('Admin.mail.graphStep1', ['<b>' . esc(lang('Admin.mail.application')) . '</b>', '<code class="font-mono text-[12px] bg-white border border-line rounded-sm px-1.5 py-0.5">Mail.ReadWrite</code>']) . '</li>'
            . '<li>' . $tx('Admin.mail.inboxPolicy', ['<i>' . esc(lang('Admin.mail.accessPolicy')) . '</i>']) . '</li>'
            . '<li>' . $tx('Admin.mail.inboxPolling', ['<code class="font-mono text-[12px] bg-white border border-line rounded-sm px-1.5 py-0.5">php spark tickets:cron</code>']) . '</li>'
            . '</ol></div>'
            . '<div class="flex items-center gap-2">'
            . th_btn(esc(lang('Common.btn.save')), 'type="submit"', 'brand', '', 'md')
            . '</div></div>'
        ) ?>
      </form>
      <form method="post" action="<?= site_url('app/admin/graph/fetch') ?>" class="mt-3">
        <?= csrf_field() ?>
        <?= th_card('<div class="flex items-center gap-3 p-4">'
            . '<span class="w-8 h-8 rounded-lg bg-canvas border border-line grid place-items-center text-muted">' . th_icon('refresh', 'w-4 h-4') . '</span>'
            . '<div class="flex-1"><div class="text-[13px] font-medium text-ink">' . esc(lang('Admin.mail.fetchNow')) . '</div>'
            . '<div class="text-[12px] text-muted">' . esc(lang('Admin.mail.fetchNowHint')) . '</div></div>'
            . th_btn(esc(lang('Admin.mail.fetchMail')), 'type="submit"', 'ghost', 'refresh')
            . '</div>') ?>
      </form>

      <?php
        $imapOn  = ($settings['imap_enabled'] ?? '0') === '1';
        $imapEnc = $settings['imap_encryption'] ?? 'ssl';
        $code    = static fn (string $s) => '<code class="font-mono text-[12px] bg-white border border-line rounded-sm px-1.5 py-0.5">' . esc($s) . '</code>';
      ?>
      <form method="post" action="<?= site_url('app/admin/imap') ?>" class="mt-3">
        <?= csrf_field() ?>
        <?= th_card(
            th_card_head(esc(lang('Admin.mail.imap.title')), '<span class="' . ($imapOn ? 'text-brand' : 'text-faint') . ' font-semibold">' . esc($imapOn ? lang('Admin.state.enabled') : lang('Admin.state.disabled')) . '</span>')
            . '<div class="p-4 grid sm:grid-cols-2 gap-3.5">'
            . '<label class="sm:col-span-2 flex items-center gap-2.5 rounded-lg border border-line bg-canvas p-3 cursor-pointer">'
            . '<input type="checkbox" name="imap_enabled" value="1" ' . ($imapOn ? 'checked' : '') . ' class="w-[15px] h-[15px] rounded-sm border-line">'
            . '<span class="text-[13px] font-medium text-ink">' . esc(lang('Admin.mail.imap.enable')) . '</span>'
            . '<span class="text-[12px] text-muted">' . esc(lang('Admin.mail.imap.enableHint')) . '</span></label>'

            . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.mail.imap.server')) . '</span>'
            . '<input name="imap_host" value="' . esc($settings['imap_host'] ?? '', 'attr') . '" placeholder="imap.gmail.com" autocomplete="off" class="' . $inputCls . '"></label>'
            . '<div class="grid grid-cols-2 gap-3.5">'
            . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.mail.port')) . '</span>'
            . '<input name="imap_port" inputmode="numeric" value="' . esc($settings['imap_port'] ?? '', 'attr') . '" placeholder="993" class="' . $inputCls . '"></label>'
            . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.mail.encryption')) . '</span>'
            . '<select name="imap_encryption" class="' . $inputCls . '">'
            . implode('', array_map(static fn ($k, $v) => '<option value="' . $k . '"' . ($imapEnc === $k ? ' selected' : '') . '>' . esc(th_t('Admin.mail.imap.enc.' . $k, (string) $v)) . '</option>', array_keys(\App\Libraries\ImapMail::ENCRYPTIONS), \App\Libraries\ImapMail::ENCRYPTIONS))
            . '</select></label></div>'

            . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.mail.username')) . '</span>'
            . '<input name="imap_username" value="' . esc($settings['imap_username'] ?? '', 'attr') . '" placeholder="servicedesk@yourcompany.com" autocomplete="off" class="' . $inputCls . '"></label>'
            . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.mail.password')) . '</span>'
            . '<input name="imap_password" type="password" value="" placeholder="' . esc(($settings['imap_password'] ?? '') !== '' ? lang('Admin.secretSaved') : lang('Admin.mail.imap.passwordHint'), 'attr') . '" autocomplete="new-password" class="' . $inputCls . '"></label>'

            . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.mail.imap.folder')) . '</span>'
            . '<input name="imap_folder" value="' . esc($settings['imap_folder'] ?? '', 'attr') . '" placeholder="INBOX" class="' . $inputCls . '"></label>'
            . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.mail.imap.trusted')) . ' <span class="font-normal text-muted">' . esc(lang('Admin.mail.imap.trustedHint')) . '</span></span>'
            . '<input name="imap_trusted_authserv" value="' . esc($settings['imap_trusted_authserv'] ?? '', 'attr') . '" placeholder="mx.google.com" autocomplete="off" class="' . $inputCls . '"></label>'

            . '<div class="sm:col-span-2 rounded-lg border border-line bg-canvas p-3 text-[13px] text-ink-500 leading-relaxed">'
            . '<ul class="list-disc ml-4 space-y-1">'
            . '<li>' . esc(lang('Admin.mail.imap.note1')) . '</li>'
            . '<li>' . $tx('Admin.mail.imap.note2', ['cmd' => $code('php spark tickets:cron')], ['mb' => \App\Libraries\Mail\ImapClient::MAX_MESSAGE_BYTES >> 20]) . '</li>'
            . '<li>' . $tx('Admin.mail.imap.note3', ['<b>Gmail</b>', $code('imap.gmail.com'), $code('mx.google.com')]) . '</li>'
            . '<li>' . $tx('Admin.mail.imap.note4', ['<b>' . esc(lang('Admin.mail.imap.trusted')) . '</b>', '<i>Authentication-Results</i>']) . '</li>'
            . '</ul></div>'
            . '</div>'
            . '<div class="flex flex-wrap items-center gap-2 px-4 py-3.5 border-t border-line bg-canvas rounded-b-xl">'
            . '<span class="text-[12px] text-muted">' . esc(lang('Admin.mail.imap.saveFirst')) . '</span>'
            . '<div class="flex-1"></div>'
            . th_btn(esc(lang('Admin.testConnection')), 'type="submit" form="imap-actions" formaction="' . site_url('app/admin/imap/test') . '"', 'ghost', 'zap')
            . th_btn(esc(lang('Admin.mail.fetchMail')), 'type="submit" form="imap-actions" formaction="' . site_url('app/admin/imap/fetch') . '"', 'ghost', 'refresh')
            . th_btn(esc(lang('Common.btn.save')), 'type="submit"', 'brand', '', 'md')
            . '</div>'
        ) ?>
      </form>
      <?php /* Its own form, so Enter in a field above saves rather than tests. */ ?>
      <form id="imap-actions" method="post" action="<?= site_url('app/admin/imap/test') ?>" hidden><?= csrf_field() ?></form>

      <?php $inboundOn = ($settings['inbound_email_enabled'] ?? '0') === '1'; ?>
      <form method="post" action="<?= site_url('app/admin/inbound') ?>" class="mt-3">
        <?= csrf_field() ?>
        <?= th_card(
            th_card_head(esc(lang('Admin.mail.inbound.title')), '<span class="' . ($inboundOn ? 'text-brand' : 'text-faint') . ' font-semibold">' . esc($inboundOn ? lang('Admin.state.enabled') : lang('Admin.state.disabled')) . '</span>')
            . '<div class="p-4 space-y-3">'
            . '<label class="flex items-center gap-2.5 rounded-lg border border-line bg-canvas p-3 cursor-pointer">'
            . '<input type="checkbox" name="inbound_email_enabled" value="1" ' . ($inboundOn ? 'checked' : '') . ' class="w-[15px] h-[15px] rounded-sm border-line">'
            . '<span class="text-[13px] font-medium text-ink">' . esc(lang('Admin.mail.inbound.enable')) . '</span></label>'
            . '<div class="rounded-lg border border-line bg-canvas p-3 text-[13px] text-ink-500 leading-relaxed">'
            . esc(lang('Admin.mail.inbound.intro'))
            . '<div class="mt-1.5"><code class="font-mono text-[12px] bg-white border border-line rounded-sm px-1.5 py-0.5 select-all">POST ' . site_url('api/inbound-email') . '</code></div>'
            . '<div class="mt-1.5">' . $tx('Admin.mail.inbound.header', ['<code class="font-mono text-[12px] bg-white border border-line rounded-sm px-1.5 py-0.5">X-Inbound-Secret: ' . esc($settings['inbound_email_secret'] ?? '') . '</code>']) . '</div>'
            . '<div class="mt-1.5">' . $tx('Admin.mail.inbound.header', ['<code class="font-mono text-[12px] bg-white border border-line rounded-sm px-1.5 py-0.5">Content-Type: application/json</code>']) . '</div>'
            . '<div class="mt-1.5">' . $tx('Admin.mail.inbound.body', array_map(static fn ($c) => '<code class="font-mono text-[12px]">' . esc($c) . '</code>', [
                'from' => 'from', 'nameAddr' => 'Name <address>', 'subject' => 'subject', 'text' => 'text', 'fromName' => 'from_name', 'messageId' => 'message_id',
                'inReplyTo' => 'in_reply_to', 'references' => 'references', 'headers' => 'headers', 'attachments' => 'attachments', 'attShape' => '[{"name","content"}]',
            ])) . '</div>'
            . '</div>'
            . '<div class="grid sm:grid-cols-2 gap-3">'
            . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1">' . esc(lang('Admin.mail.inbound.unknown')) . '</span>'
            . th_select('inbound_unknown_policy', (string) ($settings['inbound_unknown_policy'] ?? 'create'), [['create', lang('Admin.mail.inbound.unknownCreate')], ['drop', lang('Admin.mail.inbound.unknownDrop')]]) . '</label>'
            . '<div><label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1">' . esc(lang('Admin.mail.inbound.reopen')) . '</span>'
            . '<input type="number" min="0" max="365" name="inbound_reopen_days" value="' . esc((string) ($settings['inbound_reopen_days'] ?? '5'), 'attr') . '" class="' . $inputCls . '"></label>'
            . '<p class="text-[12px] text-faint mt-1">' . esc(lang('Admin.mail.inbound.reopenHint')) . '</p></div>'
            . '</div>'
            . '<div class="flex items-center gap-2">'
            . th_btn(esc(lang('Common.btn.save')), 'type="submit"', 'brand', '', 'md')
            . th_btn(esc(lang('Admin.mail.inbound.regenerate')), 'type="submit" name="regenerate" value="1"', 'ghost', '', 'md')
            . '</div></div>'
        ) ?>
      </form>

      <?php elseif ($tab === 'integrations'): ?>
      <?php
        // Shown exactly once, straight after creation.
        $freshToken = session()->getFlashdata('new_api_token');
        $tokenRows = '';
        foreach ($apiTokens as $tk) {
            $revoked = (bool) $tk['revoked_at'];
            $expired = ! $revoked && ! empty($tk['expires_at']) && strtotime($tk['expires_at']) < time();
            $tokenRows .= '<div class="flex flex-wrap items-center gap-3 px-4 py-2.5 border-b border-line last:border-0">'
                . '<span class="flex-1 min-w-0"><span class="block text-[13px] font-medium ' . ($revoked || $expired ? 'text-faint line-through' : 'text-ink') . ' truncate">' . esc($tk['name']) . '</span>'
                . '<span class="block text-[12px] text-faint">' . esc(lang('Admin.api.actsAs', [$tk['who']])) . ' · ' . esc(lang('Admin.api.created', [th_day($tk['created_at'])]))
                . ' · ' . esc(! empty($tk['expires_at']) ? lang($expired ? 'Admin.api.expired' : 'Admin.api.expires', [th_day($tk['expires_at'])]) : lang('Admin.api.neverExpires')) . '</span></span>'
                . '<span class="w-[150px] text-[12px] text-muted">' . esc($tk['last_used_at'] ? lang('Admin.api.used', [th_rel($tk['last_used_at'])]) : lang('Admin.api.neverUsed')) . '</span>'
                . ($revoked
                    ? '<span class="w-[86px] text-right text-[12px] text-faint">' . esc(lang('Admin.api.revoked')) . '</span>'
                    : '<form method="post" action="' . site_url('app/admin/tokens/' . $tk['id'] . '/revoke') . '" class="w-[86px] flex justify-end"'
                      . ' data-confirm="' . esc(lang('Admin.api.revokeConfirm', [$tk['name']]), 'attr') . '"'
                      . ' data-confirm-label="' . esc(lang('Admin.api.revoke'), 'attr') . '" data-confirm-title="' . esc(lang('Admin.api.revokeTitle'), 'attr') . '">' . csrf_field()
                      . th_btn(esc(lang('Admin.api.revoke')), 'type="submit"', 'danger') . '</form>')
                . '</div>';
        }
        if (! $tokenRows) {
            $tokenRows = th_empty('link', lang('Admin.api.emptyTitle'), lang('Admin.api.emptyBody'));
        }

        echo th_card(
            th_card_head(esc(lang('Admin.api.title')), '<span class="text-muted">' . esc(lang('Admin.api.sub')) . '</span>')
            . ($freshToken
                ? '<div class="px-4 py-3 bg-brand-50 border-b border-brand-100">'
                  . '<div class="text-[12px] font-semibold text-brand mb-1">' . esc(lang('Admin.api.copyNow')) . '</div>'
                  . '<code class="block px-2.5 py-2 rounded-lg bg-white border border-brand-100 font-mono text-[12px] text-ink break-all">' . esc($freshToken) . '</code></div>'
                : '')
            . '<form method="post" action="' . site_url('app/admin/tokens') . '" class="flex flex-wrap items-center gap-2 px-4 py-3 border-b border-line">' . csrf_field()
            . '<input name="name" required aria-label="' . esc(lang('Admin.api.name'), 'attr') . '" placeholder="' . esc(lang('Admin.api.namePlaceholder'), 'attr') . '" class="flex-1 min-w-[220px] h-8 px-2.5 rounded-lg border border-line text-[13px] placeholder:text-faint focus:border-brand">'
            . '<select name="user_id" required aria-label="' . esc(lang('Admin.api.actsAsLabel'), 'attr') . '" title="' . esc(lang('Admin.api.actsAsTitle'), 'attr') . '" class="h-8 px-2 rounded-lg border border-line bg-white text-[13px] min-w-[180px]">'
            . '<option value="">' . esc(lang('Admin.api.actsAsPick')) . '</option>'
            . implode('', array_map(static fn ($a) => (int) $a['active'] && ($a['role'] !== 'Administrator' || (int) $a['id'] === (int) $me['id'])
                ? '<option value="' . (int) $a['id'] . '"' . ((int) $a['id'] === (int) $me['id'] ? ' selected' : '') . '>' . esc($a['name']) . ' · ' . esc(th_t('Common.role.' . $a['role'], $a['role'])) . '</option>'
                : '', $agents))
            . '</select>'
            . '<input name="expires_days" type="number" min="1" max="3650" step="1" aria-label="' . esc(lang('Admin.api.expiresDays'), 'attr') . '" placeholder="' . esc(lang('Admin.api.expiresDays'), 'attr') . '" title="' . esc(lang('Admin.api.expiresTitle'), 'attr') . '" class="w-[230px] h-8 px-2.5 rounded-lg border border-line text-[13px] placeholder:text-faint focus:border-brand">'
            . th_btn(esc(lang('Admin.api.create')), 'type="submit"', 'brand') . '</form>'
            . '<div class="px-4 py-2.5 bg-canvas border-b border-line text-[12px] text-muted">'
            . $tx('Admin.api.help', [
                '<code class="font-mono">Authorization: Bearer &lt;token&gt;</code>',
                '<code class="font-mono">GET/POST /api/tickets</code>, <code class="font-mono">GET /api/tickets/{code}</code>, <code class="font-mono">POST /api/tickets/{code}/reply</code>',
            ]) . '</div>'
            . $tokenRows
        );
      ?>

      <?php
        $pdqOn = ($settings['pdq_enabled'] ?? '0') === '1';
        $pdqKeySet = ($settings['pdq_api_key'] ?? '') !== '';
        $pdqLast = $settings['pdq_last_sync'] ?? '';
      ?>
      <form method="post" action="<?= site_url('app/admin/pdq') ?>">
        <?= csrf_field() ?>
        <?= th_card(
            th_card_head(esc(lang('Admin.pdq.title')), '<span class="' . ($pdqOn ? 'text-brand' : 'text-faint') . ' font-semibold">' . esc($pdqOn ? lang('Admin.state.enabled') : lang('Admin.state.disabled')) . '</span>')
            . '<div class="p-4 grid sm:grid-cols-2 gap-3.5">'

            . '<label class="sm:col-span-2 flex items-center gap-2.5 rounded-lg border border-line bg-canvas p-3 cursor-pointer">'
            . '<input type="checkbox" name="pdq_enabled" value="1" ' . ($pdqOn ? 'checked' : '') . ' class="w-[15px] h-[15px] rounded-sm border-line">'
            . '<span class="text-[13px] font-medium text-ink">' . esc(lang('Admin.pdq.enable')) . '</span></label>'

            . '<label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.pdq.apiKey')) . '</span>'
            . '<input name="pdq_api_key" type="password" value="" placeholder="' . esc($pdqKeySet ? lang('Admin.secretSaved') : lang('Admin.pdq.apiKeyHint'), 'attr') . '" autocomplete="new-password" class="' . $inputCls . '"></label>'

            . '<div class="sm:col-span-2"><label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.pdq.baseUrl')) . '</span>'
            . '<input name="pdq_base_url" value="' . esc($settings['pdq_base_url'] ?? 'https://app.pdq.com/v1/api', 'attr') . '" class="' . $inputCls . ' font-mono text-[12px]">'
            . '</label><p class="text-[12px] text-faint mt-1">' . esc(lang('Admin.pdq.baseUrlHint')) . '</p></div>'

            . '<label class="sm:col-span-2 flex items-center gap-2.5 rounded-lg border border-line bg-canvas p-3 cursor-pointer">'
            . '<input type="checkbox" name="pdq_auto_sync" value="1" ' . (($settings['pdq_auto_sync'] ?? '0') === '1' ? 'checked' : '') . ' class="w-[15px] h-[15px] rounded-sm border-line">'
            . '<span class="text-[13px] font-medium text-ink">' . esc(lang('Admin.pdq.autoSync')) . '</span>'
            . '<span class="text-[12px] text-muted">' . $tx('Admin.pdq.autoSyncHint', ['<code class="font-mono text-[12px] bg-white border border-line rounded-sm px-1.5 py-0.5">php spark tickets:cron</code>']) . '</span></label>'

            . '<div class="sm:col-span-2 rounded-lg border border-line bg-canvas p-3 text-[13px] text-ink-500 leading-relaxed">'
            . esc(lang('Admin.pdq.matching'))
            . ($pdqLast !== '' ? '<div class="mt-1.5 text-muted">' . $tx('Admin.pdq.lastSync', ['<span class="font-mono text-[12px]">' . th_date($pdqLast) . '</span>']) . '</div>' : '')
            . '</div>'

            . '</div>'
            . '<div class="flex items-center gap-2 px-4 py-3.5 border-t border-line bg-canvas rounded-b-xl">'
            . '<div class="flex-1"></div>'
            . th_btn(esc(lang('Admin.saveSettings')), 'type="submit"', 'brand', '', 'md')
            . '</div>'
        ) ?>
      </form>
      <div class="mt-3 grid sm:grid-cols-2 gap-3">
        <form method="post" action="<?= site_url('app/admin/pdq/test') ?>">
          <?= csrf_field() ?>
          <?= th_card('<div class="flex items-center gap-3 p-4">'
              . '<span class="w-8 h-8 rounded-lg bg-canvas border border-line grid place-items-center text-muted">' . th_icon('zap', 'w-4 h-4') . '</span>'
              . '<div class="flex-1"><div class="text-[13px] font-medium text-ink">' . esc(lang('Admin.testConnection')) . '</div>'
              . '<div class="text-[12px] text-muted">' . esc(lang('Admin.pdq.testHint')) . '</div></div>'
              . th_btn(esc(lang('Admin.pdq.test')), 'type="submit"', 'ghost', 'zap')
              . '</div>') ?>
        </form>
        <form method="post" action="<?= site_url('app/admin/pdq/sync') ?>">
          <?= csrf_field() ?>
          <?= th_card('<div class="flex items-center gap-3 p-4">'
              . '<span class="w-8 h-8 rounded-lg bg-canvas border border-line grid place-items-center text-muted">' . th_icon('refresh', 'w-4 h-4') . '</span>'
              . '<div class="flex-1"><div class="text-[13px] font-medium text-ink">' . esc(lang('Admin.pdq.syncNow')) . '</div>'
              . '<div class="text-[12px] text-muted">' . esc(lang('Admin.pdq.syncHint')) . '</div></div>'
              . th_btn(esc(lang('Admin.pdq.sync')), 'type="submit"', 'ghost', 'refresh')
              . '</div>') ?>
        </form>
      </div>

      <?php elseif ($tab === 'audit'): ?>
      <?= th_card(
          th_card_head(esc(lang('Admin.audit.title')), '<span class="text-muted">' . esc(lang('Admin.audit.sub')) . '</span>')
          . th_table(th_table_head([[esc(lang('Admin.audit.col.when')), 'w-[150px]'], [esc(lang('Admin.audit.col.who')), 'w-[170px]'], [esc(lang('Admin.audit.col.action')), 'w-[190px]'], [esc(lang('Admin.audit.col.detail')), 'flex-1']]),
              implode('', array_map(static function ($row) use ($users) {
                  $who = $row['user_id'] ? ($users[(int) $row['user_id']]['name'] ?? '#' . $row['user_id']) : lang('Admin.audit.system');

                  return '<div role="row" class="flex flex-wrap md:flex-nowrap items-center gap-3 px-4 py-2 border-b border-line last:border-0">'
                      . '<span role="cell" class="w-[150px] font-mono text-[12px] text-muted">' . th_date($row['created_at']) . '</span>'
                      . '<span role="cell" class="w-[170px] text-[13px] text-ink truncate">' . esc($who) . '</span>'
                      . '<span role="cell" class="w-[190px] font-mono text-[12px] text-ink-500">' . esc($row['action']) . '</span>'
                      . '<span role="cell" class="flex-1 text-[13px] text-muted truncate">' . esc($row['detail']) . '</span>'
                      . '</div>';
              }, $auditRows)), lang('Admin.audit.title'), th_empty('book', lang('Admin.audit.emptyTitle'), lang('Admin.audit.emptyBody')))
      ) ?>

      <?php elseif ($tab === 'sso'): ?>
      <?php $azureOn = ($settings['azure_enabled'] ?? '0') === '1'; ?>
      <form method="post" action="<?= site_url('app/admin/sso') ?>">
        <?= csrf_field() ?>
        <?= th_card(
            th_card_head(esc(lang('Admin.sso.title')), '<span class="' . ($azureOn ? 'text-brand' : 'text-faint') . ' font-semibold">' . esc($azureOn ? lang('Admin.state.enabled') : lang('Admin.state.disabled')) . '</span>')
            . '<div class="p-4 grid sm:grid-cols-2 gap-3.5">'

            . '<label class="sm:col-span-2 flex items-center gap-2.5 rounded-lg border border-line bg-canvas p-3 cursor-pointer">'
            . '<input type="checkbox" name="azure_enabled" value="1" ' . ($azureOn ? 'checked' : '') . ' class="w-[15px] h-[15px] rounded-sm border-line">'
            . '<span class="text-[13px] font-medium text-ink">' . esc(lang('Admin.sso.enable')) . '</span></label>'

            . '<div><label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.sso.tenant')) . '</span>'
            . '<input name="azure_tenant_id" value="' . esc($settings['azure_tenant_id'] ?? '', 'attr') . '" placeholder="00000000-0000-0000-0000-000000000000" class="' . $inputCls . ' font-mono text-[12px]">'
            . '</label><p class="text-[12px] text-faint mt-1">' . $tx('Admin.sso.tenantHint', ['<code class="font-mono">common</code>', '<code class="font-mono">organizations</code>']) . '</p></div>'
            . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.sso.clientId')) . '</span>'
            . '<input name="azure_client_id" value="' . esc($settings['azure_client_id'] ?? '', 'attr') . '" class="' . $inputCls . ' font-mono text-[12px]"></label>'

            . '<label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.sso.secret')) . '</span>'
            . '<input name="azure_client_secret" type="password" value="" placeholder="' . esc(($settings['azure_client_secret'] ?? '') !== '' ? lang('Admin.secretSaved') : lang('Admin.sso.secretHint'), 'attr') . '" autocomplete="new-password" class="' . $inputCls . '"></label>'

            . '<label class="sm:col-span-2 flex items-center gap-2.5 rounded-lg border border-line bg-canvas p-3 cursor-pointer">'
            . '<input type="checkbox" name="azure_autoprovision" value="1" ' . (($settings['azure_autoprovision'] ?? '1') === '1' ? 'checked' : '') . ' class="w-[15px] h-[15px] rounded-sm border-line">'
            . '<span class="text-[13px] font-medium text-ink">' . esc(lang('Admin.sso.autoprovision')) . '</span>'
            . '<span class="text-[12px] text-muted">' . esc(lang('Admin.sso.autoprovisionHint')) . '</span></label>'

            . '<div><label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.sso.agentGroup')) . '</span>'
            . '<input name="sso_agent_group" value="' . esc($settings['sso_agent_group'] ?? '', 'attr') . '" placeholder="00000000-0000-0000-0000-000000000000" class="' . $inputCls . ' font-mono text-[12px]">'
            . '</label><p class="text-[12px] text-faint mt-1">' . esc(lang('Admin.sso.agentGroupHint')) . '</p></div>'
            . '<div><label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.sso.adminGroup')) . '</span>'
            . '<input name="sso_admin_group" value="' . esc($settings['sso_admin_group'] ?? '', 'attr') . '" placeholder="00000000-0000-0000-0000-000000000000" class="' . $inputCls . ' font-mono text-[12px]">'
            . '</label><p class="text-[12px] text-faint mt-1">' . esc(lang('Admin.sso.adminGroupHint')) . '</p></div>'

            . '<div class="sm:col-span-2 rounded-lg border border-line bg-canvas p-3">'
            . '<div class="text-[11px] font-semibold uppercase tracking-[.09em] text-faint mb-1.5">' . esc(lang('Admin.sso.checklist')) . '</div>'
            . '<ol class="text-[13px] text-ink-500 leading-relaxed list-decimal ml-4 space-y-1">'
            . '<li>' . esc(lang('Admin.sso.step1')) . '</li>'
            . '<li>' . $tx('Admin.sso.step2', ['<b>Web</b>', '<code class="font-mono text-[12px] bg-white border border-line rounded-sm px-1.5 py-0.5 select-all">' . site_url('auth/azure/callback') . '</code>']) . '</li>'
            . '<li>' . $tx('Admin.sso.step3', ['<b>' . esc(lang('Admin.sso.value')) . '</b>']) . '</li>'
            . '<li>' . $tx('Admin.sso.step4', ['<span class="font-mono text-[12px]">User.Read</span>']) . '</li>'
            . '<li>' . $tx('Admin.sso.step5', ['<b>' . esc(lang('Admin.sso.securityGroups')) . '</b>', '<b>' . esc(lang('Admin.sso.groupId')) . '</b>']) . '</li>'
            . '</ol></div>'

            . '</div>'
            . '<div class="flex items-center gap-2 px-4 py-3.5 border-t border-line bg-canvas rounded-b-xl">'
            . '<span class="text-[12px] text-muted">' . esc(lang('Admin.sso.matching')) . '</span>'
            . '<div class="flex-1"></div>'
            . th_btn(esc(lang('Admin.saveSettings')), 'type="submit"', 'brand', '', 'md')
            . '</div>'
        ) ?>
      </form>
      <?php elseif (! empty($pluginTab)): ?>
      <?php // View-local helpers are not part of the view data; hand them to the plug-in explicitly.
        $this->setData(['inputCls' => $inputCls, 'groupsById' => $groupsById, 'orgsById' => $orgsById, 'hoursById' => $hoursById]); ?>
      <?= $this->include('agent/admin/' . $pluginTab) ?>
      <?php endif ?>
    </div>
  </div>
</div>
<?= $this->endSection() ?>

<?= $this->section('modals') ?>
<template id="tpl-addAgent">
  <form method="post" action="<?= site_url('app/admin/agents') ?>" data-modal-title="<?= esc(lang('Admin.agents.inviteTitle'), 'attr') ?>" data-submit="<?= esc(lang('Admin.agents.sendInvite'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.form.fullName') ?><span class="text-alert"> *</span></span>
        <input name="name" required class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.form.workEmail') ?><span class="text-alert"> *</span></span>
        <input name="email" type="email" required class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.form.jobTitle') ?></span>
        <input name="title" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.agents.col.role') ?></span>
        <select name="role" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]"><?php foreach (['Agent', 'Supervisor', 'Administrator'] as $r): ?><option value="<?= $r ?>"><?= esc(lang('Common.role.' . $r)) ?></option><?php endforeach ?></select></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.agents.col.group') ?></span>
        <select name="group_id" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <?php foreach ($groups as $g): ?><option value="<?= $g['id'] ?>"><?= esc($g['name']) ?></option><?php endforeach ?>
        </select></label>
    </div>
  </form>
</template>

<template id="tpl-addGroup">
  <form method="post" action="<?= site_url('app/admin/groups') ?>" data-modal-title="<?= esc(lang('Admin.groups.new'), 'attr') ?>" data-submit="<?= esc(lang('Admin.groups.create'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid gap-3.5">
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.groups.name') ?><span class="text-alert"> *</span></span>
        <input name="name" required class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.groups.covers') ?></span>
        <input name="description" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.hours.title') ?></span>
        <select name="hours_id" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <?php foreach ($hours as $h): ?><option value="<?= $h['id'] ?>"><?= esc($h['name']) ?></option><?php endforeach ?>
        </select></label>
    </div>
  </form>
</template>

<template id="tpl-addSla">
  <form method="post" action="<?= site_url('app/admin/slas') ?>" data-modal-title="<?= esc(lang('Admin.sla.newTitle'), 'attr') ?>" data-submit="<?= esc(lang('Admin.sla.create'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.sla.name') ?><span class="text-alert"> *</span></span>
        <input name="name" required class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.sla.firstResponse') ?></span>
        <input name="first_response" placeholder="<?= esc(lang('Admin.sla.firstResponsePlaceholder'), 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.sla.resolution') ?></span>
        <input name="resolution" placeholder="<?= esc(lang('Admin.sla.resolutionPlaceholder'), 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.sla.clock') ?></span>
        <select name="hours" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]"><option value="Business hours"><?= lang('Admin.sla.clockValue.Business hours') ?></option><option value="24×7"><?= lang('Admin.sla.clockValue.24×7') ?></option></select></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.sla.escalation') ?></span>
        <input name="escalation" placeholder="<?= esc(lang('Admin.sla.escalationPlaceholder'), 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.sla.appliesTo') ?></span>
        <select name="priority" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]"><option value=""><?= lang('Admin.sla.anyPriority') ?></option><?php foreach (array_keys(TH_PRIORITY) as $pr): ?><option value="<?= esc($pr, 'attr') ?>"><?= esc(th_t('Common.priority.' . $pr, $pr)) ?></option><?php endforeach ?></select>
        <span class="block text-[12px] text-muted mt-1"><?= lang('Admin.sla.appliesToHint') ?></span></label>
    </div>
  </form>
</template>

<?php
// Small helper for the "danger zone" delete form embedded inside edit modals.
$dangerDelete = static function (string $action, string $confirm, string $label = '') {
    $label = $label !== '' ? $label : lang('Admin.delete');

    return '<form method="post" action="' . $action . '" data-confirm="' . esc($confirm, 'attr') . '" data-confirm-label="' . esc($label, 'attr') . '" class="pt-1">'
        . csrf_field()
        . th_btn(esc($label), 'type="submit"', 'danger', 'trash') . '</form>';
};
?>

<?php foreach ($agents as $a): ?>
<template id="tpl-editAgent-<?= $a['id'] ?>">
  <form method="post" action="<?= site_url('app/admin/agents/' . $a['id']) ?>" data-modal-title="<?= esc(lang('Admin.editNamed', [$a['name']]), 'attr') ?>" data-modal-sub="<?= esc($a['email'], 'attr') ?>" data-submit="<?= esc(lang('Common.btn.save'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.form.fullName') ?><span class="text-alert"> *</span></span>
        <input name="name" required value="<?= esc($a['name'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.form.jobTitle') ?></span>
        <input name="title" value="<?= esc($a['title'] ?? '', 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.agents.col.role') ?></span>
        <select name="role" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <?php foreach (['Agent', 'Supervisor', 'Administrator'] as $r): ?><option value="<?= $r ?>" <?= $a['role'] === $r ? 'selected' : '' ?>><?= esc(lang('Common.role.' . $r)) ?></option><?php endforeach ?>
        </select></label>
      <label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.agents.col.group') ?></span>
        <select name="group_id" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <?php foreach ($groups as $g): ?><option value="<?= $g['id'] ?>" <?= (int) $a['group_id'] === (int) $g['id'] ? 'selected' : '' ?>><?= esc($g['name']) ?></option><?php endforeach ?>
        </select></label>
    </div>
  </form>
</template>
<?php endforeach ?>

<template id="tpl-addPerson">
  <form method="post" action="<?= site_url('app/admin/people') ?>" data-modal-title="<?= esc(lang('Admin.people.addTitle'), 'attr') ?>" data-modal-sub="<?= esc(lang('Admin.people.addSub'), 'attr') ?>" data-submit="<?= esc(lang('Admin.people.add'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.form.fullName') ?><span class="text-alert"> *</span></span>
        <input name="name" required class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.form.workEmail') ?><span class="text-alert"> *</span></span>
        <input name="email" type="email" required class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.form.jobTitle') ?></span>
        <input name="title" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.people.col.dept') ?></span>
        <input name="dept" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.people.col.site') ?></span>
        <select name="site" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <?php foreach (TH_SITES as $s): ?><option><?= $s ?></option><?php endforeach ?>
        </select></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.people.col.phone') ?></span>
        <input name="phone" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.people.col.org') ?></span>
        <?= $orgSelect(null) ?></label>
    </div>
  </form>
</template>

<?php foreach ($requesters as $u): ?>
<template id="tpl-editPerson-<?= $u['id'] ?>">
  <div data-modal-title="<?= esc(lang('Admin.editNamed', [$u['name']]), 'attr') ?>" data-modal-sub="<?= esc($u['email'], 'attr') ?>" data-submit="<?= esc(lang('Common.btn.save'), 'attr') ?>">
  <form method="post" action="<?= site_url('app/admin/people/' . $u['id']) ?>" data-primary>
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.form.fullName') ?><span class="text-alert"> *</span></span>
        <input name="name" required value="<?= esc($u['name'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.form.jobTitle') ?></span>
        <input name="title" value="<?= esc($u['title'] ?? '', 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.people.col.dept') ?></span>
        <input name="dept" value="<?= esc($u['dept'] ?? '', 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.people.col.site') ?></span>
        <select name="site" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <?php foreach (TH_SITES as $s): ?><option <?= ($u['site'] ?? '') === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach ?>
        </select></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.people.col.phone') ?></span>
        <input name="phone" value="<?= esc($u['phone'] ?? '', 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.people.col.org') ?></span>
        <?= $orgSelect(isset($u['org_id']) ? (int) $u['org_id'] : null) ?></label>
    </div>
  </form>
  <div class="mt-4 pt-3 border-t border-line flex flex-wrap items-center gap-2">
    <span class="text-[11px] font-semibold uppercase tracking-[.09em] text-faint mr-1"><?= lang('Admin.people.theirData') ?></span>
    <a href="<?= site_url('app/admin/people/' . $u['id'] . '/export') ?>" class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border border-line bg-white text-[13px] font-medium text-ink-500 hover:bg-canvas"><?= th_icon('note', 'w-3.5 h-3.5') ?><?= lang('Admin.people.export') ?></a>
    <form method="post" action="<?= site_url('app/admin/people/' . $u['id'] . '/anonymize') ?>" class="inline"
          data-confirm="<?= esc(lang('Admin.people.anonymizeConfirm', ['name' => $u['name'], 'id' => (string) $u['id']]), 'attr') ?>"
          data-confirm-label="<?= esc(lang('Admin.people.anonymize'), 'attr') ?>" data-confirm-title="<?= esc(lang('Admin.people.anonymizeTitle'), 'attr') ?>">
      <?= csrf_field() ?>
      <?= th_btn(esc(lang('Admin.people.anonymize')), 'type="submit"', 'danger', 'trash') ?>
    </form>
  </div>
  </div>
</template>
<?php endforeach ?>

<?php foreach ($groups as $g): ?>
<template id="tpl-editGroup-<?= $g['id'] ?>">
  <div data-modal-title="<?= esc(lang('Admin.editNamed', [$g['name']]), 'attr') ?>" data-submit="<?= esc(lang('Common.btn.save'), 'attr') ?>">
    <form method="post" action="<?= site_url('app/admin/groups/' . $g['id']) ?>" data-primary>
      <?= csrf_field() ?>
      <div class="grid gap-3.5">
        <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.groups.name') ?><span class="text-alert"> *</span></span>
          <input name="name" required value="<?= esc($g['name'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
        <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.groups.covers') ?></span>
          <input name="description" value="<?= esc($g['description'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
        <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.hours.title') ?></span>
          <select name="hours_id" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
            <?php foreach ($hours as $h): ?><option value="<?= $h['id'] ?>" <?= (int) $g['hours_id'] === (int) $h['id'] ? 'selected' : '' ?>><?= esc($h['name']) ?></option><?php endforeach ?>
          </select></label>
      </div>
    </form>
    <?= $dangerDelete(site_url('app/admin/groups/' . $g['id'] . '/delete'), lang('Admin.groups.deleteConfirm', [$g['name']])) ?>
  </div>
</template>
<?php endforeach ?>

<?php foreach ($slas as $s): ?>
<template id="tpl-editSla-<?= $s['id'] ?>">
  <div data-modal-title="<?= esc(lang('Admin.editNamed', [$s['name']]), 'attr') ?>" data-submit="<?= esc(lang('Common.btn.save'), 'attr') ?>">
  <form method="post" action="<?= site_url('app/admin/slas/' . $s['id']) ?>" data-primary>
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.sla.name') ?><span class="text-alert"> *</span></span>
        <input name="name" required value="<?= esc($s['name'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.sla.firstResponse') ?></span>
        <input name="first_response" value="<?= esc($s['first_response'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.sla.resolution') ?></span>
        <input name="resolution" value="<?= esc($s['resolution'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.sla.clock') ?></span>
        <select name="hours" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <option value="Business hours" <?= $s['hours'] === 'Business hours' ? 'selected' : '' ?>><?= lang('Admin.sla.clockValue.Business hours') ?></option>
          <option value="24×7" <?= $s['hours'] === '24×7' ? 'selected' : '' ?>><?= lang('Admin.sla.clockValue.24×7') ?></option>
        </select></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.sla.escalation') ?></span>
        <input name="escalation" value="<?= esc($s['escalation'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.sla.appliesTo') ?></span>
        <select name="priority" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]"><option value=""><?= lang('Admin.sla.anyPriority') ?></option><?php foreach (array_keys(TH_PRIORITY) as $pr): ?><option value="<?= esc($pr, 'attr') ?>"<?= ($s['priority'] ?? '') === $pr ? ' selected' : '' ?>><?= esc(th_t('Common.priority.' . $pr, $pr)) ?></option><?php endforeach ?></select>
        <span class="block text-[12px] text-muted mt-1"><?= lang('Admin.sla.appliesToHint') ?></span></label>
    </div>
  </form>
  <div class="mt-3"><?= $dangerDelete(site_url('app/admin/slas/' . $s['id'] . '/delete'), lang('Admin.sla.deleteConfirm', [$s['name']])) ?></div>
  </div>
</template>
<?php endforeach ?>

<?php
/* ---------- automation builder renderers ---------- */
$autoSelectCls = 'h-9 px-2 rounded-lg border border-line bg-white text-[13px] text-ink-500';
$autoInputCls  = 'flex-1 min-w-0 h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand';

$condRow = static function (array $c = []) use ($fieldLabels, $opLabels, $autoSelectCls, $autoInputCls) {
    $html = '<div class="flex items-center gap-2" data-auto-row>'
        . '<select name="cond_field[]" aria-label="' . esc(lang('Admin.rules.builder.condField'), 'attr') . '" class="' . $autoSelectCls . ' w-[170px] shrink-0">';
    foreach ($fieldLabels as $k => $label) {
        $html .= '<option value="' . $k . '"' . (($c['field'] ?? 'subject') === $k ? ' selected' : '') . '>' . esc($label) . '</option>';
    }
    $html .= '</select><select name="cond_op[]" aria-label="' . esc(lang('Admin.rules.builder.comparison'), 'attr') . '" class="' . $autoSelectCls . ' w-[140px] shrink-0">';
    foreach ($opLabels as $k => $label) {
        $html .= '<option value="' . $k . '"' . (($c['op'] ?? 'contains') === $k ? ' selected' : '') . '>' . esc($label) . '</option>';
    }
    $html .= '</select><input name="cond_value[]" aria-label="' . esc(lang('Admin.rules.builder.condValue'), 'attr') . '" value="' . esc($c['value'] ?? '', 'attr') . '" placeholder="' . esc(lang('Admin.rules.builder.valuePlaceholder'), 'attr') . '" class="' . $autoInputCls . '">'
        . '<button type="button" data-auto-remove aria-label="' . esc(lang('Admin.rules.builder.removeCond'), 'attr') . '" class="w-7 h-7 grid place-items-center rounded-md text-faint hover:text-alert hover:bg-alert-50 shrink-0">' . th_icon('x', 'w-3.5 h-3.5') . '</button></div>';

    return $html;
};

$actValueControl = static function (string $type, string $value) use ($groups, $agents, $templates, $autoInputCls) {
    $sel = static function (array $pairs, string $value) {
        $h = '';
        foreach ($pairs as [$v, $l]) {
            $h .= '<option value="' . esc((string) $v, 'attr') . '"' . ((string) $v === $value ? ' selected' : '') . '>' . esc($l) . '</option>';
        }

        return $h;
    };
    $base = 'flex-1 min-w-0 h-9 px-2 rounded-lg border border-line bg-white text-[13px]';
    $al   = ' aria-label="' . esc(lang('Admin.rules.builder.actValue'), 'attr') . '"';

    return match ($type) {
        'set_status'   => '<select name="act_value[]"' . $al . ' class="' . $base . '">' . $sel(array_map(static fn ($s) => [$s, th_t('Common.status.' . $s, $s)], array_keys(TH_STATUS)), $value) . '</select>',
        'set_priority' => '<select name="act_value[]"' . $al . ' class="' . $base . '">' . $sel(array_map(static fn ($s) => [$s, th_t('Common.priority.' . $s, $s)], array_keys(TH_PRIORITY)), $value) . '</select>',
        'move_group'   => '<select name="act_value[]"' . $al . ' class="' . $base . '">' . $sel(array_map(static fn ($g) => [$g['id'], $g['name']], $groups), $value) . '</select>',
        'assign_agent' => '<select name="act_value[]"' . $al . ' class="' . $base . '">' . $sel(array_map(static fn ($a) => [$a['id'], $a['name']], array_values(array_filter($agents, static fn ($a) => (int) $a['active']))), $value) . '</select>',
        'escalate'     => '<input type="hidden" name="act_value[]" value=""><span class="text-[12px] text-faint self-center">' . esc(lang('Admin.rules.builder.noValue')) . '</span>',
        'add_tag'      => '<input name="act_value[]"' . $al . ' value="' . esc($value, 'attr') . '" placeholder="' . esc(lang('Admin.rules.builder.tagPlaceholder'), 'attr') . '" class="' . $autoInputCls . '">',
        'webhook'      => '<input name="act_value[]"' . $al . ' type="url" value="' . esc($value, 'attr') . '" placeholder="https://hooks.example.com/..." class="' . $autoInputCls . ' font-mono text-[12px]">',
        'email_template' => '<select name="act_value[]"' . $al . ' class="' . $base . '">' . $sel(array_map(static fn ($t) => [$t['id'], $t['name'] . ' → ' . $t['recipient']], $templates), $value) . '</select>',
        default        => '<textarea name="act_value[]"' . $al . ' rows="3" placeholder="' . esc(lang('Admin.rules.builder.messagePlaceholder'), 'attr') . '" class="flex-1 min-w-0 px-2.5 py-2 rounded-lg border border-line text-[13px] font-mono leading-relaxed focus:border-brand">' . esc($value) . '</textarea>',
    };
};

$actRow = static function (array $a = []) use ($actValueControl, $autoSelectCls) {
    $types = [
        'set_status' => lang('Admin.rules.action.set_status'), 'set_priority' => lang('Admin.rules.action.set_priority'), 'move_group' => lang('Admin.rules.action.move_group'),
        'assign_agent' => lang('Admin.rules.action.assign_agent'), 'add_tag' => lang('Admin.rules.action.add_tag'), 'escalate' => lang('Admin.rules.action.escalate'),
        'add_note' => lang('Admin.rules.action.add_note'), 'email_requester' => lang('Admin.rules.action.email_requester'), 'email_agent' => lang('Admin.rules.action.email_agent'),
        'email_template' => lang('Admin.rules.action.email_template'), 'webhook' => lang('Admin.rules.action.webhook'),
    ];
    $type = $a['type'] ?? 'set_status';
    $html = '<div class="flex items-start gap-2" data-auto-row>'
        . '<select name="act_type[]" data-act-type aria-label="' . esc(lang('Admin.rules.builder.action'), 'attr') . '" class="' . $autoSelectCls . ' w-[170px] shrink-0">';
    foreach ($types as $k => $label) {
        $html .= '<option value="' . $k . '"' . ($type === $k ? ' selected' : '') . '>' . esc($label) . '</option>';
    }
    $html .= '</select><span data-value-slot class="flex-1 min-w-0 flex">' . $actValueControl($type, (string) ($a['value'] ?? '')) . '</span>'
        . '<button type="button" data-auto-remove aria-label="' . esc(lang('Admin.rules.builder.removeAct'), 'attr') . '" class="w-7 h-7 grid place-items-center rounded-md text-faint hover:text-alert hover:bg-alert-50 shrink-0 mt-1">' . th_icon('x', 'w-3.5 h-3.5') . '</button></div>';

    return $html;
};

$ruleForm = static function (?array $r, string $formAction) use ($condRow, $actRow) {
    $conditions = $r ? (json_decode($r['conditions'] ?? '[]', true) ?: []) : [];
    $actions    = $r ? (json_decode($r['actions'] ?? '[]', true) ?: []) : [['type' => 'set_status', 'value' => 'Open']];

    $html = '<form method="post" action="' . $formAction . '" data-primary>' . csrf_field()
        . '<div class="grid gap-3.5">'
        . '<div class="grid sm:grid-cols-2 gap-3.5">'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.rules.builder.name')) . '<span class="text-alert"> *</span></span>'
        . '<input name="name" required value="' . esc($r['name'] ?? '', 'attr') . '" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.rules.builder.runsWhen')) . '</span>'
        . '<select name="when_event" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">';
    foreach (['Ticket is created', 'Ticket is updated', 'Time is reached'] as $w) {
        $html .= '<option value="' . esc($w, 'attr') . '"' . (($r['when_event'] ?? 'Ticket is created') === $w ? ' selected' : '') . '>' . esc(lang('Admin.rules.event.' . $w)) . '</option>';
    }
    $html .= '</select></label></div>'

        . '<div><div class="flex items-center justify-between mb-1.5">'
        . '<span class="block text-[12px] font-medium text-ink-500">' . esc(lang('Admin.rules.builder.conditions')) . ' <span class="text-faint font-normal">' . esc(lang('Admin.rules.builder.conditionsHint')) . '</span></span>'
        . '<button type="button" data-auto-add="cond" class="text-[12px] text-brand font-medium hover:underline">' . esc(lang('Admin.rules.builder.addCond')) . '</button></div>'
        . '<div class="space-y-2" data-auto-rows="cond" role="group" aria-label="' . esc(lang('Admin.rules.builder.conditions'), 'attr') . '">' . implode('', array_map($condRow, $conditions)) . '</div></div>'

        . '<div><div class="flex items-center justify-between mb-1.5">'
        . '<span class="block text-[12px] font-medium text-ink-500">' . esc(lang('Admin.rules.builder.actions')) . '<span class="text-alert"> *</span></span>'
        . '<button type="button" data-auto-add="act" class="text-[12px] text-brand font-medium hover:underline">' . esc(lang('Admin.rules.builder.addAct')) . '</button></div>'
        . '<div class="space-y-2" data-auto-rows="act" role="group" aria-label="' . esc(lang('Admin.rules.builder.actions'), 'attr') . '">' . implode('', array_map($actRow, $actions)) . '</div></div>'

        . '<p class="text-[12px] text-faint leading-relaxed">' . esc(lang('Admin.rules.builder.help')) . '</p>'
        . '</div></form>';

    return $html;
};
?>

<template id="tpl-autoCondRow"><?= $condRow() ?></template>
<template id="tpl-autoActRow"><?= $actRow() ?></template>

<template id="tpl-addRule">
  <div data-modal-title="<?= esc(lang('Admin.rules.newTitle'), 'attr') ?>" data-modal-width="max-w-2xl" data-submit="<?= esc(lang('Admin.rules.create'), 'attr') ?>">
    <?= $ruleForm(null, site_url('app/admin/rules')) ?>
  </div>
</template>

<?php foreach ($rules as $r): ?>
<template id="tpl-editRule-<?= $r['id'] ?>">
  <div data-modal-title="<?= esc(lang('Admin.editNamed', [$r['name']]), 'attr') ?>" data-modal-width="max-w-2xl" data-submit="<?= esc(lang('Common.btn.save'), 'attr') ?>">
    <?= $ruleForm($r, site_url('app/admin/rules/' . $r['id'])) ?>
    <div class="mt-3"><?= $dangerDelete(site_url('app/admin/rules/' . $r['id'] . '/delete'), lang('Admin.rules.deleteConfirm', [$r['name']])) ?></div>
  </div>
</template>
<?php endforeach ?>

<script<?= \App\Libraries\Csp::attr() ?>>
window.THAUTO = {
  // [stored value, label in the current language], like the server-rendered rows.
  statuses: <?= th_js(array_map(static fn ($s) => [$s, th_t('Common.status.' . $s, $s)], array_keys(TH_STATUS))) ?>,
  priorities: <?= th_js(array_map(static fn ($s) => [$s, th_t('Common.priority.' . $s, $s)], array_keys(TH_PRIORITY))) ?>,
  groups: <?= th_js(array_map(static fn ($g) => [(string) $g['id'], $g['name']], $groups)) ?>,
  agents: <?= th_js(array_map(static fn ($a) => [(string) $a['id'], $a['name']], array_values(array_filter($agents, static fn ($a) => (int) $a['active'])))) ?>,
  templates: <?= th_js(array_map(static fn ($t) => [(string) $t['id'], $t['name'] . ' → ' . $t['recipient']], $templates)) ?>,
  // UI strings for the client-side row builder in app.js.
  i18n: <?= th_js(['actionValue' => lang('Admin.rules.builder.actValue'), 'noValue' => lang('Admin.rules.builder.noValue'), 'tagPlaceholder' => lang('Admin.rules.builder.tagPlaceholder'), 'messagePlaceholder' => lang('Admin.rules.builder.messagePlaceholder')]) ?>
};
</script>

<?php foreach ($fields as $f): ?>
<template id="tpl-editField-<?= $f['id'] ?>">
  <div data-modal-title="<?= esc(lang('Admin.editNamed', [$f['label']]), 'attr') ?>" data-submit="<?= esc(lang('Common.btn.save'), 'attr') ?>">
  <form method="post" action="<?= site_url('app/admin/fields/' . $f['id']) ?>" data-primary>
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.fields.label') ?><span class="text-alert"> *</span></span>
        <input name="label" required value="<?= esc($f['label'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.fields.type') ?></span>
        <select name="type" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <?php foreach (['Text', 'Paragraph', 'Dropdown', 'Checkbox', 'Date', 'Lookup'] as $ft): ?><option value="<?= $ft ?>" <?= $f['type'] === $ft ? 'selected' : '' ?>><?= lang('Admin.fields.types.' . $ft) ?></option><?php endforeach ?>
        </select></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.fields.required') ?></span>
        <select name="required" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <option value="no" <?= ! $f['required'] ? 'selected' : '' ?>><?= lang('Common.btn.no') ?></option>
          <option value="yes" <?= $f['required'] ? 'selected' : '' ?>><?= lang('Common.btn.yes') ?></option>
        </select></label>
      <label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.fields.options') ?></span>
        <input name="options" value="<?= esc(implode(', ', json_decode($f['options'] ?? '[]', true) ?: []), 'attr') ?>" placeholder="<?= esc(lang('Admin.fields.optionsPlaceholder'), 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <div class="sm:col-span-2 flex items-center gap-5">
        <label class="inline-flex items-center gap-2 text-[13px] text-ink-500"><input type="checkbox" name="agents" value="1" <?= $f['agents'] ? 'checked' : '' ?> class="w-[15px] h-[15px] rounded-sm border-line"> <?= lang('Admin.fields.col.agents') ?></label>
        <label class="inline-flex items-center gap-2 text-[13px] text-ink-500"><input type="checkbox" name="portal" value="1" <?= $f['portal'] ? 'checked' : '' ?> class="w-[15px] h-[15px] rounded-sm border-line"> <?= lang('Admin.fields.col.portal') ?></label>
      </div>
    </div>
  </form>
  <div class="mt-3"><?= $dangerDelete(site_url('app/admin/fields/' . $f['id'] . '/delete'), lang('Admin.fields.deleteConfirm', [$f['label']])) ?></div>
  </div>
</template>
<?php endforeach ?>

<?php
$routeFields = static function (array $r, array $groups, array $agents) {
    $html = '<div class="grid sm:grid-cols-2 gap-3.5">'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.routing.matchTypeLabel')) . '</span>'
        . '<select name="match_type" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">';
    foreach (['Category', 'Subject contains', 'Source'] as $mt) {
        $html .= '<option value="' . $mt . '"' . (($r['match_type'] ?? 'Category') === $mt ? ' selected' : '') . '>' . esc(lang('Admin.routing.matchType.' . $mt)) . '</option>';
    }
    $html .= '</select></label>'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.routing.matchValue')) . '<span class="text-alert"> *</span></span>'
        . '<input name="match_value" required value="' . esc($r['match_value'] ?? '', 'attr') . '" placeholder="' . esc(lang('Admin.routing.matchValuePlaceholder'), 'attr') . '" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.routing.routeToTeam')) . '<span class="text-alert"> *</span></span>'
        . '<select name="group_id" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">';
    foreach ($groups as $g) {
        $html .= '<option value="' . $g['id'] . '"' . ((int) ($r['group_id'] ?? 0) === (int) $g['id'] ? ' selected' : '') . '>' . esc($g['name']) . '</option>';
    }
    $html .= '</select></label>'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.routing.position')) . '</span>'
        . '<input name="position" type="number" min="0" value="' . (int) ($r['position'] ?? 10) . '" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] font-mono focus:border-brand"></label>'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.routing.alsoAssign')) . '</span>'
        . '<select name="agent_id" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]"><option value="">' . esc(lang('Admin.routing.nobody')) . '</option>';
    foreach ($agents as $a) {
        if ((int) $a['active']) {
            $html .= '<option value="' . $a['id'] . '"' . ((int) ($r['agent_id'] ?? 0) === (int) $a['id'] ? ' selected' : '') . '>' . esc($a['name']) . '</option>';
        }
    }
    $html .= '</select></label>'
        . '<label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5">' . esc(lang('Admin.routing.alsoPriority')) . '</span>'
        . '<select name="priority" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]"><option value="">' . esc(lang('Admin.routing.keepPriority')) . '</option>';
    foreach (['Urgent', 'High', 'Medium', 'Low'] as $pr) {
        $html .= '<option value="' . $pr . '"' . (($r['priority'] ?? '') === $pr ? ' selected' : '') . '>' . esc(lang('Common.priority.' . $pr)) . '</option>';
    }

    return $html . '</select></label></div>';
};
?>
<template id="tpl-addRoute">
  <form method="post" action="<?= site_url('app/admin/routing') ?>" data-modal-title="<?= esc(lang('Admin.routing.newTitle'), 'attr') ?>" data-modal-width="max-w-xl" data-submit="<?= esc(lang('Admin.routing.add'), 'attr') ?>">
    <?= csrf_field() ?>
    <?= $routeFields([], $groups, $agents) ?>
  </form>
</template>

<?php foreach ($routes as $r): ?>
<template id="tpl-editRoute-<?= $r['id'] ?>">
  <div data-modal-title="<?= esc(lang('Admin.routing.editTitle'), 'attr') ?>" data-modal-width="max-w-xl" data-submit="<?= esc(lang('Common.btn.save'), 'attr') ?>">
    <form method="post" action="<?= site_url('app/admin/routing/' . $r['id']) ?>" data-primary>
      <?= csrf_field() ?>
      <?= $routeFields($r, $groups, $agents) ?>
    </form>
    <div class="mt-3"><?= $dangerDelete(site_url('app/admin/routing/' . $r['id'] . '/delete'), lang('Admin.routing.deleteConfirm')) ?></div>
  </div>
</template>
<?php endforeach ?>

<template id="tpl-addHours">
  <form method="post" action="<?= site_url('app/admin/hours') ?>" data-modal-title="<?= esc(lang('Admin.hours.add'), 'attr') ?>" data-submit="<?= esc(lang('Admin.hours.add'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Common.label.name') ?><span class="text-alert"> *</span></span>
        <input name="name" required class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.hours.tz') ?></span>
        <input name="tz" placeholder="America/Toronto" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] font-mono focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.hours.days') ?></span>
        <input name="days" placeholder="<?= esc(lang('Admin.hours.daysPlaceholder'), 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.hours.hours') ?></span>
        <input name="time_range" placeholder="08:00 - 18:00" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] font-mono focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.hours.holidays') ?></span>
        <input name="holidays" placeholder="<?= esc(lang('Admin.hours.holidaysPlaceholder'), 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <div class="sm:col-span-2"><label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.hours.holidayDates') ?></span>
        <textarea name="holiday_dates" rows="3" placeholder="2026-12-25, 2026-12-26, 2027-01-01"
          class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] font-mono leading-relaxed focus:border-brand"></textarea></label>
        <p class="text-[12px] text-faint mt-1"><?= lang('Admin.hours.holidayDatesHint') ?></p></div>
    </div>
  </form>
</template>

<?php foreach ($hours as $h): ?>
<template id="tpl-editHours-<?= $h['id'] ?>">
  <form method="post" action="<?= site_url('app/admin/hours/' . $h['id']) ?>" data-modal-title="<?= esc(lang('Admin.editNamed', [$h['name']]), 'attr') ?>" data-submit="<?= esc(lang('Common.btn.save'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Common.label.name') ?><span class="text-alert"> *</span></span>
        <input name="name" required value="<?= esc($h['name'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.hours.tz') ?></span>
        <input name="tz" value="<?= esc($h['tz'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] font-mono focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.hours.days') ?></span>
        <input name="days" value="<?= esc($h['days'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.hours.hours') ?></span>
        <input name="time_range" value="<?= esc($h['time_range'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] font-mono focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.hours.holidays') ?></span>
        <input name="holidays" value="<?= esc($h['holidays'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <div class="sm:col-span-2"><label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.hours.holidayDates') ?></span>
        <textarea name="holiday_dates" rows="3" placeholder="2026-12-25, 2026-12-26, 2027-01-01"
          class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] font-mono leading-relaxed focus:border-brand"><?= esc(implode(', ', json_decode($h['holiday_dates'] ?? '[]', true) ?: [])) ?></textarea></label>
        <p class="text-[12px] text-faint mt-1"><?= lang('Admin.hours.holidayDatesHint') ?></p></div>
    </div>
  </form>
</template>
<?php endforeach ?>

<?php foreach ($templates as $t): ?>
<template id="tpl-editTemplate-<?= $t['id'] ?>">
  <form method="post" action="<?= site_url('app/admin/templates/' . $t['id']) ?>" data-modal-title="<?= esc($t['name'], 'attr') ?>"
        data-modal-sub="<?= esc(lang('Admin.email.sentTo', [th_t('Admin.email.recipientLower.' . $t['recipient'], strtolower($t['recipient'])), th_t('Admin.email.trigger.' . $t['trigger_event'], $t['trigger_event'])]), 'attr') ?>"
        data-modal-width="max-w-xl" data-submit="<?= esc(lang('Admin.email.save'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid gap-3.5">
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.email.subject') ?><span class="text-alert"> *</span></span>
        <input name="subject" required value="<?= esc($t['subject'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] font-mono focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.email.body') ?></span>
        <textarea name="body" rows="9" class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] font-mono leading-relaxed focus:border-brand"><?= esc($t['body'] ?? '') ?></textarea></label>
      <p class="text-[12px] text-faint leading-relaxed"><?= lang('Admin.email.placeholders') ?>
        <code class="font-mono">{{ticket.id}}</code> <code class="font-mono">{{ticket.subject}}</code> <code class="font-mono">{{ticket.priority}}</code>
        <code class="font-mono">{{ticket.due}}</code> <code class="font-mono">{{ticket.url}}</code> <code class="font-mono">{{ticket.agent_url}}</code>
        <code class="font-mono">{{requester.name}}</code> <code class="font-mono">{{requester.first}}</code>
        <code class="font-mono">{{agent.name}}</code> <code class="font-mono">{{agent.first}}</code> <code class="font-mono">{{message}}</code> <code class="font-mono">{{service.name}}</code></p>
    </div>
  </form>
</template>
<?php endforeach ?>

<template id="tpl-addField">
  <form method="post" action="<?= site_url('app/admin/fields') ?>" data-modal-title="<?= esc(lang('Admin.fields.newTitle'), 'attr') ?>" data-modal-sub="<?= esc(lang('Admin.fields.newSub'), 'attr') ?>" data-submit="<?= esc(lang('Admin.fields.add'), 'attr') ?>">
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <label class="block sm:col-span-2"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.fields.label') ?><span class="text-alert"> *</span></span>
        <input name="label" required class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.fields.type') ?></span>
        <select name="type" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <?php foreach (['Text', 'Paragraph', 'Dropdown', 'Checkbox', 'Date', 'Lookup'] as $ft): ?><option value="<?= $ft ?>"><?= lang('Admin.fields.types.' . $ft) ?></option><?php endforeach ?>
        </select></label>
      <label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.fields.required') ?></span>
        <select name="required" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]"><option value="no"><?= lang('Common.btn.no') ?></option><option value="yes"><?= lang('Common.btn.yes') ?></option></select></label>
      <div class="sm:col-span-2"><label class="block"><span class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= lang('Admin.fields.options') ?></span>
        <input name="options" placeholder="<?= esc(lang('Admin.fields.optionsExample'), 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></label>
        <p class="text-[12px] text-faint mt-1"><?= lang('Admin.fields.optionsHint') ?></p></div>
      <div class="sm:col-span-2 flex items-center gap-5">
        <label class="inline-flex items-center gap-2 text-[13px] text-ink-500"><input type="checkbox" name="agents" value="1" checked class="w-[15px] h-[15px] rounded-sm border-line"> <?= lang('Admin.fields.agentForm') ?></label>
        <label class="inline-flex items-center gap-2 text-[13px] text-ink-500"><input type="checkbox" name="portal" value="1" class="w-[15px] h-[15px] rounded-sm border-line"> <?= lang('Admin.fields.portalForm') ?></label>
      </div>
    </div>
  </form>
</template>
<?= $this->endSection() ?>
