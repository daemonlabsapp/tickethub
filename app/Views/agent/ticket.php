<?= $this->extend('layouts/agent') ?>
<?= $this->section('content') ?>

<?php
helper('i18n');
$requester = $users[(int) $t['requester_id']] ?? null;
$s   = th_sla($t);
$grp = null;
foreach ($groups as $g) {
    if ((int) $g['id'] === (int) $t['group_id']) {
        $grp = $g;
    }
}
$tags = json_decode($t['tags'] ?? '[]', true) ?: [];
$open = th_is_open($t);
$base = site_url('app/tickets/' . $t['code']);

// One autosaving select per property. th_select keeps a value that has dropped
// out of the option list (inactive agent, deleted group) selected, labelled
// $currentLabel, so the control never shows a different value than the ticket holds.
$propForm = static function (string $field, string $value, array $opts, string $label, ?string $currentLabel = null) use ($base) {
    return '<form method="post" action="' . $base . '/update" class="*:w-full">' . csrf_field()
        . '<input type="hidden" name="field" value="' . $field . '">'
        . th_select('value', $value, $opts, 'data-autosubmit id="prop-' . $field . '"', $label, $currentLabel)
        . '</form>';
};

// Current values that may not be in their option lists.
$curAgent = $t['agent_id'] ? ($users[(int) $t['agent_id']] ?? null) : null;
$agentCurLabel = $curAgent ? ((int) $curAgent['active'] ? $curAgent['name'] : lang('Tickets.ticket.inactive', [$curAgent['name']])) : null;
$groupOpts = array_map(static fn ($g) => [$g['id'], $g['name']], $groups);
if (empty($t['group_id'])) {
    $groupOpts = array_merge([['', lang('Tickets.ticket.noGroup')]], $groupOpts); // otherwise the first group would look selected
}
// Display names for the fixed vocabularies; option values stay the stored English.
$statusOpts   = array_map(static fn ($s) => [$s, th_t('Common.status.' . $s, $s)], array_keys(TH_STATUS));
$priorityOpts = array_map(static fn ($s) => [$s, th_t('Common.priority.' . $s, $s)], array_keys(TH_PRIORITY));
$typeOpts     = array_map(static fn ($s) => [$s, th_t('Common.type.' . $s, $s)], ['Incident', 'Service request']);

/*
 * Timeline display for system events. Automation runs are stored as one raw
 * log line ('Automation "Rule": action, action'); show a short human summary
 * instead and keep the raw text in a disclosure. Unknown lines return null and
 * render as before. Only the display changes, never what is stored.
 */
$sysEvent = static function (string $body): ?array {
    if (! preg_match('/^Automation "(.+?)": (.+)$/su', $body, $m)) {
        return null;
    }
    $name = $m[1];
    if (mb_strlen($name) > 30) {
        $cut  = mb_substr($name, 0, 30);
        $name = (mb_strrpos($cut, ' ') > 12 ? mb_substr($cut, 0, mb_strrpos($cut, ' ')) : $cut) . '…';
    }
    // Split the action list on commas outside quotes.
    $parts = preg_split('/,\s+(?=(?:[^"]*"[^"]*")*[^"]*$)/u', $m[2]) ?: [$m[2]];
    $out   = [];
    $icon  = 'zap';
    foreach ($parts as $p) {
        $p = trim($p);
        if (preg_match('/^template "(.+)" NOT sent/u', $p, $x)) {
            $out[] = lang('Tickets.auto.notSent');
            $icon  = 'mail';
        } elseif (preg_match('/^sent template "(.+)" to (\d+) recipients?$/u', $p, $x)) {
            $out[] = lang('Tickets.auto.sent', ['name' => $x[1], 'n' => (int) $x[2]]);
            $icon  = 'mail';
        } elseif (preg_match('/^template "(.+)" has no reachable (.+)$/u', $p, $x)) {
            $out[] = lang('Tickets.auto.noReachable', [th_t('Tickets.auto.recipient.' . $x[2], $x[2])]);
            $icon  = 'mail';
        } elseif (preg_match('/^no recipient for template "(.+)"$/u', $p)) { // older wording
            $out[] = lang('Tickets.auto.noRecipient');
            $icon  = 'mail';
        } elseif (preg_match('/^emailed (requester|assignee)$/u', $p, $x)) {
            $out[] = lang($x[1] === 'requester' ? 'Tickets.auto.emailedRequester' : 'Tickets.auto.emailedAssignee');
            $icon  = 'mail';
        } elseif (preg_match('/^tagged "(.+)"$/u', $p, $x)) {
            $out[] = lang('Tickets.auto.tagged', [$x[1]]);
        } elseif ($p === 'email template missing or disabled') {
            $out[] = lang('Tickets.auto.noTemplate');
            $icon  = 'mail';
        } elseif (preg_match('/^webhook delivered/u', $p)) {
            $out[] = lang('Tickets.auto.webhookOk');
        } elseif (preg_match('/^webhook (not sent|failed|rejected)/u', $p, $x)) {
            $out[] = lang($x[1] === 'rejected' ? 'Tickets.auto.webhookRejected' : 'Tickets.auto.webhookFailed');
        } elseif (preg_match('/^(status|priority) → (.+)$/u', $p, $x)) {
            $out[] = lang('Tickets.auto.' . $x[1] . 'Set', [th_t('Common.' . $x[1] . '.' . $x[2], $x[2])]);
        } elseif ($p === 'no applicable changes') {
            $out[] = lang('Tickets.auto.nothing');
        } else {
            $out[] = $p;
        }
    }

    return ['icon' => $icon, 'text' => lang('Tickets.auto.ran', ['name' => $name, 'actions' => implode(', ', $out)])];
};
?>
<div class="fade-in">
  <div class="bg-white border-b border-line px-5 py-3.5 sticky top-0 z-20">
    <div class="max-w-[1400px] mx-auto">
      <div class="flex items-center gap-2 text-[12px] text-muted mb-2">
        <a href="<?= site_url('app/tickets') ?>" class="inline-flex items-center gap-1 hover:text-ink"><?= th_icon('back', 'w-3.5 h-3.5') ?> <?= esc(lang('Tickets.ticket.back')) ?></a>
        <span class="text-line">/</span><span class="font-mono"><?= esc($t['code']) ?></span>
      </div>
      <div class="flex flex-wrap items-center gap-3">
        <i class="led <?= TH_PRIORITY[$t['priority']]['dot'] ?>"></i>
        <h1 class="font-display text-[20px] font-semibold text-ink flex-1 min-w-[240px] flex items-center gap-2"><?= esc($t['subject']) ?>
          <button type="button" data-modal="editSubject" class="text-faint hover:text-ink shrink-0" title="<?= esc(lang('Tickets.ticket.editSubject'), 'attr') ?>" aria-label="<?= esc(lang('Tickets.ticket.editSubject'), 'attr') ?>"><?= th_icon('edit', 'w-4 h-4') ?></button></h1>
        <?= th_status_chip($t['status']) ?>
        <div class="flex items-center gap-2">
          <?php if ($open): ?>
          <form method="post" action="<?= $base ?>/resolve"><?= csrf_field() ?><?= th_btn(esc(lang('Tickets.ticket.resolve')), 'type="submit"', 'brand', 'check') ?></form>
          <?php else: ?>
          <form method="post" action="<?= $base ?>/reopen"><?= csrf_field() ?><?= th_btn(esc(lang('Tickets.ticket.reopen')), 'type="submit"', 'ghost', 'refresh') ?></form>
          <?php endif ?>
          <form method="post" action="<?= $base ?>/escalate"><?= csrf_field() ?><?= th_btn(esc(lang('Tickets.ticket.escalate')), 'type="submit"', 'ghost', 'warn') ?></form>
          <?php /* Secondary and destructive actions live behind "More" so the header fits a phone.
                   <details> opens and closes natively; app.js (composer section) closes it on an outside click or Escape. */ ?>
          <details data-menu class="relative">
            <summary class="list-none [&::-webkit-details-marker]:hidden inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border border-line bg-white text-[13px] font-medium text-ink-500 hover:bg-canvas cursor-pointer transition"><?= esc(lang('Tickets.ticket.more')) ?><?= th_icon('down', 'w-3.5 h-3.5') ?></summary>
            <div class="absolute right-0 top-9 z-30 w-[210px] bg-white border border-line rounded-xl shadow-pop p-1">
              <button type="button" data-fetch-modal="<?= site_url('app/tickets/' . $t['code'] . '/merge-search') ?>" class="w-full flex items-center gap-2.5 h-9 px-2.5 rounded-lg hover:bg-canvas text-[13px] text-ink-500 text-left"><?= th_icon('link', 'w-4 h-4 text-faint') ?><?= esc(lang('Tickets.ticket.merge')) ?></button>
              <?php if (! empty($canTemplate)): ?>
              <button type="button" data-modal="saveTemplate" class="w-full flex items-center gap-2.5 h-9 px-2.5 rounded-lg hover:bg-canvas text-[13px] text-ink-500 text-left"><?= th_icon('layers', 'w-4 h-4 text-faint') ?><?= esc(lang('Tickets.ticket.saveTemplate')) ?></button>
              <?php endif ?>
              <div class="my-1 h-px bg-line"></div>
              <form method="post" action="<?= $base ?>/delete" data-confirm="<?= esc(lang('Tickets.ticket.deleteBody', ['code' => $t['code'], 'n' => count($messages)]), 'attr') ?>" data-confirm-title="<?= esc(lang('Tickets.ticket.deleteTitle'), 'attr') ?>" data-confirm-label="<?= esc(lang('Tickets.ticket.deleteLabel'), 'attr') ?>">
                <?= csrf_field() ?>
                <button type="submit" class="w-full flex items-center gap-2.5 h-9 px-2.5 rounded-lg hover:bg-alert-50 text-[13px] text-alert text-left"><?= th_icon('trash', 'w-4 h-4') ?><?= esc(lang('Tickets.ticket.delete')) ?></button>
              </form>
            </div>
          </details>
        </div>
      </div>
      <div class="flex flex-wrap items-center gap-x-4 gap-y-1 mt-2 text-[12px] text-muted">
        <span><?= esc(lang('Tickets.ticket.openedBy', ['when' => th_rel($t['created_at']), 'who' => $requester['name'] ?? '—'])) ?></span>
        <span>·</span><span><?= esc(lang('Tickets.ticket.via', [$t['source']])) ?></span>
        <span>·</span><span><?= esc($grp['name'] ?? '—') ?></span>
        <span>·</span><span class="font-mono" style="color:<?= th_sla_color($t) ?>"><?= esc(lang('Tickets.ticket.sla', [th_sla_label($t)])) ?></span>
      </div>
    </div>
  </div>

  <div class="max-w-[1400px] mx-auto p-5 grid xl:grid-cols-[1fr_340px] gap-4 items-start">
    <div class="space-y-4 min-w-0">
      <?php if ($approval): ?>
      <!-- The request is gated: nothing should be worked until this is decided. -->
      <div class="bg-signal-50 border border-signal-100 rounded-xl p-4">
        <div class="flex flex-wrap items-start gap-3">
          <span class="w-8 h-8 rounded-lg bg-white border border-signal-100 grid place-items-center text-signal-text shrink-0"><?= th_icon('lock', 'w-4 h-4') ?></span>
          <div class="min-w-0 flex-1">
            <h2 class="font-display text-[14px] font-semibold text-ink"><?= esc(lang('Tickets.approval.awaiting', [$approval['required_of']])) ?></h2>
            <p class="text-[13px] text-muted mt-0.5">
              <?= esc(lang('Tickets.approval.raised', [th_rel($approval['created_at'])])) ?>
            </p>
          </div>
          <?php if ($canDecide): $apWho = $requester['name'] ?? lang('Tickets.approval.theRequester'); ?>
          <div class="flex items-center gap-2">
            <form method="post" action="<?= $base ?>/approve" class="flex items-center gap-2"
                  data-confirm="<?= esc(lang('Tickets.approval.approveBody', ['name' => $apWho]), 'attr') ?>"
                  data-confirm-label="<?= esc(lang('Tickets.approval.approve'), 'attr') ?>" data-confirm-title="<?= esc(lang('Tickets.approval.approveTitle'), 'attr') ?>">
              <?= csrf_field() ?>
              <input name="note" placeholder="<?= esc(lang('Tickets.approval.note'), 'attr') ?>" aria-label="<?= esc(lang('Tickets.approval.noteLabel'), 'attr') ?>" class="h-8 w-[150px] px-2.5 rounded-lg border border-line bg-white text-[13px] placeholder:text-faint">
              <button type="submit" class="inline-flex items-center gap-1.5 h-8 px-3 rounded-lg bg-brand hover:bg-brand-600 text-white text-[13px] font-semibold"><?= th_icon('check', 'w-3.5 h-3.5') ?><?= esc(lang('Tickets.approval.approve')) ?></button>
            </form>
            <form method="post" action="<?= $base ?>/reject"
                  data-confirm="<?= esc(lang('Tickets.approval.rejectBody', ['name' => $apWho]), 'attr') ?>"
                  data-confirm-label="<?= esc(lang('Tickets.approval.reject'), 'attr') ?>" data-confirm-title="<?= esc(lang('Tickets.approval.rejectTitle'), 'attr') ?>">
              <?= csrf_field() ?>
              <button type="submit" class="inline-flex items-center gap-1.5 h-8 px-3 rounded-lg border border-alert-100 bg-white text-alert text-[13px] font-medium hover:bg-alert-50"><?= th_icon('x', 'w-3.5 h-3.5') ?><?= esc(lang('Tickets.approval.reject')) ?></button>
            </form>
          </div>
          <?php else: ?>
          <span class="text-[12px] text-muted"><?= esc(lang('Tickets.approval.whoDecides')) ?></span>
          <?php endif ?>
        </div>
      </div>
      <?php endif ?>

      <?php foreach ($approvalHistory as $ap): if ($ap['status'] === 'Pending') { continue; } ?>
      <div class="flex items-center gap-2.5 px-3.5 py-2.5 rounded-xl border <?= $ap['status'] === 'Approved' ? 'border-brand-100 bg-brand-50' : 'border-alert-100 bg-alert-50' ?>">
        <span class="<?= $ap['status'] === 'Approved' ? 'text-brand' : 'text-alert' ?>"><?= th_icon($ap['status'] === 'Approved' ? 'check' : 'x', 'w-4 h-4') ?></span>
        <span class="text-[13px] text-ink-500">
          <?php $apBy = $users[(int) $ap['decided_by']]['name'] ?? '—'; ?>
          <?= esc(th_t('Tickets.approval.decided.' . $ap['status'], $ap['required_of'] . ' approval ' . strtolower($ap['status']) . ' by ' . $apBy, ['what' => $ap['required_of'], 'who' => $apBy])) ?> · <?= th_rel($ap['decided_at']) ?>
          <?= $ap['note'] ? '— ' . esc($ap['note']) : '' ?>
        </span>
      </div>
      <?php endforeach ?>

      <!-- conversation -->
      <div class="space-y-3">
        <?php foreach ($messages as $m):
          $by = $users[(int) $m['user_id']] ?? null;
          $isAgent = $by && in_array($by['role'], ['Administrator', 'Supervisor', 'Agent'], true);
          if ($m['kind'] === 'system'): $ev = $sysEvent((string) $m['body']); ?>
          <?php if ($ev): ?>
          <div class="flex items-start gap-3 py-1.5"><span class="h-px flex-1 bg-line mt-2.5"></span>
            <details class="group/ev max-w-[85%] text-center">
              <summary class="list-none [&::-webkit-details-marker]:hidden inline-flex items-center gap-1.5 text-[12px] text-muted cursor-pointer hover:text-ink rounded-sm">
                <?= th_icon($ev['icon'], 'w-3.5 h-3.5 text-faint shrink-0') ?><span><?= esc($ev['text']) ?> · <span title="<?= th_date($m['created_at']) ?>"><?= th_rel($m['created_at']) ?></span></span>
                <span class="text-faint underline decoration-dotted underline-offset-2 group-open/ev:hidden"><?= esc(lang('Tickets.timeline.details')) ?></span><span class="text-faint underline decoration-dotted underline-offset-2 hidden group-open/ev:inline"><?= esc(lang('Tickets.timeline.hide')) ?></span>
              </summary>
              <p class="mt-1.5 px-3 py-2 rounded-lg bg-canvas border border-line font-mono text-[11px] text-muted text-left break-words"><?= esc($m['body']) ?></p>
            </details>
            <span class="h-px flex-1 bg-line mt-2.5"></span></div>
          <?php else: ?>
          <div class="flex items-center gap-3 py-1.5"><span class="h-px flex-1 bg-line"></span>
            <span class="text-[12px] text-faint"><?= esc($m['body']) ?> · <?= th_rel($m['created_at']) ?></span><span class="h-px flex-1 bg-line"></span></div>
          <?php endif ?>
        <?php else: $note = $m['kind'] === 'note'; ?>
          <div class="flex gap-3">
            <div class="pt-0.5"><?= th_avatar($by, 32) ?></div>
            <div class="min-w-0 flex-1 rounded-xl border p-3.5 <?= $note ? 'bg-signal-50 border-signal-100' : 'bg-white border-line' ?>">
              <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5 mb-1.5">
                <span class="max-w-full truncate text-[13px] font-semibold text-ink"><?= esc($by['name'] ?? lang('Tickets.unknown')) ?></span>
                <span class="whitespace-nowrap text-[11px] text-faint"><?= $isAgent ? esc($by['title'] ?? lang('Tickets.timeline.agent')) : esc(lang('Tickets.timeline.requester')) ?></span>
                <?php if ($note): ?><span class="inline-flex items-center gap-1 h-[18px] px-1.5 rounded-sm bg-signal-100 text-signal-text text-[11px] font-bold uppercase tracking-wide"><?= th_icon('lock', 'w-3 h-3') ?><?= esc(lang('Tickets.timeline.note')) ?></span>
                <?php elseif ($m['kind'] === 'description'): ?><span class="whitespace-nowrap text-[11px] font-bold uppercase tracking-wide text-faint"><?= esc(lang('Tickets.timeline.original')) ?></span><?php endif ?>
                <span class="ml-auto whitespace-nowrap text-[12px] text-faint" title="<?= th_date($m['created_at']) ?>"><?= th_rel($m['created_at']) ?></span>
              </div>
              <div class="text-[14px] leading-relaxed text-ink-500"><?= th_message_html($m) ?></div>
              <?= th_att_chips($m['attachments']) ?>
            </div>
          </div>
        <?php endif; endforeach ?>
      </div>

      <!-- composer -->
      <?php
        // Send-time check: the newest message and the status on screen go out
        // with the form; a public reply is held back if either moved meanwhile.
        $seenId = $messages ? max(array_map(static fn ($m) => (int) $m['id'], $messages)) : 0;
        $draft  = isset($draft) && is_array($draft) ? $draft : null;
      ?>
      <div>
      <?php if ($draft): ?>
      <div class="mb-2 flex items-start gap-2.5 px-3.5 py-2.5 rounded-xl border border-signal-100 bg-signal-50">
        <span class="text-signal-text shrink-0 mt-0.5"><?= th_icon('warn', 'w-4 h-4') ?></span>
        <p class="min-w-0 text-[13px] text-ink-500"><span class="font-semibold text-ink"><?= esc(lang('Tickets.collision.heldTitle')) ?>.</span>
          <?= esc((string) ($draft['why'] ?? '')) ?> <?= esc(lang('Tickets.collision.heldBody')) ?></p>
      </div>
      <?php endif ?>
      <?php /* Other agents on this ticket (presence.js). The live region stays in the
               DOM so changes are announced; the box inside is hidden when nobody else is here. */ ?>
      <div id="presence" role="status" aria-live="polite"
           data-url="<?= $base ?>/presence"
           data-viewing-one="<?= esc(lang('Tickets.presence.viewingOne'), 'attr') ?>"
           data-viewing-many="<?= esc(lang('Tickets.presence.viewingMany'), 'attr') ?>"
           data-typing-one="<?= esc(lang('Tickets.presence.typingOne'), 'attr') ?>"
           data-typing-many="<?= esc(lang('Tickets.presence.typingMany'), 'attr') ?>">
        <div data-presence-box hidden class="mb-2 flex items-start gap-2.5 px-3.5 py-2.5 rounded-xl border border-info-100 bg-info-50 text-[13px] text-ink-500">
          <span data-presence-icon="viewing" class="text-info shrink-0 mt-0.5"><?= th_icon('users', 'w-4 h-4') ?></span>
          <span data-presence-icon="typing" hidden class="text-signal-text shrink-0 mt-0.5"><?= th_icon('edit', 'w-4 h-4') ?></span>
          <span data-presence-text class="min-w-0"></span>
        </div>
      </div>
      <?php /* data-mode (reply|note) is set by app.js; note mode tints the editor amber and shows the lock label. */ ?>
      <section id="composerBox" data-mode="reply" class="group/composer bg-white border border-line rounded-xl shadow-card transition-colors data-[mode=note]:border-signal-400">
        <form id="composerForm" method="post" action="<?= $base ?>/message" enctype="multipart/form-data">
          <?= csrf_field() ?>
          <input type="hidden" name="kind" value="reply">
          <input type="hidden" name="seen_id" value="<?= $seenId ?>">
          <input type="hidden" name="seen_status" value="<?= esc($t['status'], 'attr') ?>">
          <div class="flex flex-wrap items-center gap-1 p-2 border-b border-line">
            <?php /* Segmented control: the inactive tab is a ghost button (same tokens as th_btn),
                     the active one is filled. app.js swaps the whole set so hover never fights the fill. */ ?>
            <button type="button" data-composer-tab="reply" aria-pressed="true" class="h-8 px-3 rounded-lg border text-[13px] font-medium transition bg-emphasis text-on-emphasis border-emphasis"><?= esc(lang('Tickets.composer.reply')) ?></button>
            <button type="button" data-composer-tab="note" aria-pressed="false" class="inline-flex items-center gap-1.5 h-8 px-3 rounded-lg border text-[13px] font-medium transition bg-white text-ink-500 border-line hover:bg-canvas"><?= th_icon('lock', 'w-3.5 h-3.5') ?><?= esc(lang('Tickets.composer.note')) ?></button>
            <div class="ml-auto flex items-center gap-2">
              <?= $this->include('agent/_canned_picker') ?>
            </div>
          </div>
          <div class="p-3 rounded-b-xl transition-colors group-data-[mode=note]/composer:bg-signal-50">
            <?php
              // Placeholders the picker fills in client-side when a response is inserted.
              $editorVars = [
                  'requester_first_name' => explode(' ', $requester['name'] ?? 'there')[0],
                  'requester_name' => $requester['name'] ?? 'there',
                  'agent_name' => $me['name'], 'ticket_code' => $t['code'], 'ticket_subject' => $t['subject'],
              ];
              // "Write to Maya…"; without a requester, the whole fallback phrase rather than its first word.
              $phReply = lang('Tickets.composer.phReply', [isset($requester['name']) ? explode(' ', $requester['name'])[0] : lang('Tickets.composer.theRequester')]);
            ?>
            <textarea id="composer" name="body" rows="5" aria-label="<?= esc(lang('Tickets.composer.message'), 'attr') ?>"
              data-editor data-toolbar="full"
              data-preview-url="<?= site_url('app/tickets/preview') ?>"
              data-upload-url="<?= $base ?>/inline-image"
              data-canned-url="<?= site_url('app/canned.json') ?>"
              data-canned-delete-url="<?= site_url('app/canned/%d/delete') ?>"
              data-vars="<?= esc(json_encode($editorVars), 'attr') ?>"
              data-ph-reply="<?= esc($phReply, 'attr') ?>"
              data-ph-note="<?= esc(lang('Tickets.composer.phNote'), 'attr') ?>"
              placeholder="<?= esc($phReply, 'attr') ?>"
              class="w-full text-[14px] leading-relaxed resize-y border-0 focus:ring-0 outline-hidden placeholder:text-faint bg-transparent"><?= $draft ? esc((string) ($draft['body'] ?? '')) : '' ?></textarea>
            <div class="flex flex-wrap items-center gap-2 pt-2 border-t border-line">
              <label class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border border-line text-[13px] text-muted hover:bg-canvas cursor-pointer">
                <?= th_icon('clip', 'w-3.5 h-3.5') ?><?= esc(lang('Tickets.composer.attach')) ?><input type="file" name="files[]" multiple class="hidden" data-file-count><span></span></label>
              <label class="inline-flex items-center gap-1.5 text-[13px] text-muted ml-1"><input type="checkbox" name="resolve_on_send" value="1"<?= ! empty($draft['resolve']) ? ' checked' : '' ?> class="w-[15px] h-[15px] rounded-sm border-line"> <?= esc(lang('Tickets.composer.resolveOnSend')) ?></label>
              <div class="flex-1"></div>
              <span class="hidden group-data-[mode=note]/composer:inline-flex items-center gap-1 text-[12px] font-medium text-signal-text"><?= th_icon('lock', 'w-3.5 h-3.5') ?><?= esc(lang('Tickets.composer.agentsOnly')) ?></span>
              <?php if (! empty($ccList)): // Public replies are copied to the Cc list; notes never are. ?>
              <span class="inline-flex group-data-[mode=note]/composer:hidden items-center gap-1 text-[12px] text-muted" title="<?= esc(implode(', ', array_column($ccList, 'email')), 'attr') ?>"><?= th_icon('mail', 'w-3.5 h-3.5') ?><?= esc(lang('Tickets.composer.ccHint', [count($ccList)])) ?></span>
              <?php endif ?>
              <span class="text-[12px] text-faint hidden sm:block"><?= esc(lang('Tickets.composer.shortcut')) ?></span>
              <button type="submit" id="composerSend" class="inline-flex items-center gap-1.5 h-8 px-3 rounded-lg text-[13px] font-semibold bg-brand text-white hover:bg-brand-600">
                <?= th_icon('send', 'w-3.5 h-3.5') ?><span id="composerSendLabel"><?= esc(lang('Tickets.composer.send')) ?></span></button>
            </div>
          </div>
        </form>
      </section>
      </div>
    </div>

    <?php /* Sidebar order: Service level, Requester, Properties, Details, then the
             cards that have something in them; empty ones fold into one row of actions. */ ?>
    <div class="space-y-4">
      <?php
        // Custom fields: editable in place (app.js, composer section:
        // form[data-autosave]). Choices (selects, checkboxes, dates) save as soon
        // as they change; typed text waits for Enter or the Save button, so a
        // blur-triggered reload never swallows the click that caused the blur. Fields not shown to
        // agents but holding a value (portal-only ones) are listed read-only underneath.
        $agentFields = array_values(array_filter($ticketFields ?? [], static fn ($f) => (int) $f['agents'] === 1));
        $shownIds    = array_map(static fn ($f) => (int) $f['id'], $agentFields);
        $readOnly    = '';
        foreach ($ticketFields ?? [] as $f) {
            if (! in_array((int) $f['id'], $shownIds, true) && isset($fieldValueMap[(int) $f['id']])) {
                $readOnly .= '<div class="flex gap-2 text-[13px]"><span class="text-muted w-[110px] shrink-0">' . esc($f['label']) . '</span>'
                    . '<span class="text-ink-500 min-w-0 break-words">' . esc($fieldValueMap[(int) $f['id']]) . '</span></div>';
            }
        }
        $detailsCard = '';
        if ($agentFields || $readOnly) {
            $inputs = '';
            foreach ($agentFields as $f) {
                $inputs .= th_custom_field($f, $fieldValueMap[(int) $f['id']] ?? null);
            }
            // The new-ticket modal renders the same fields with the same ids; keep these distinct.
            $inputs = str_replace(['id="f-cf_', 'for="f-cf_'], ['id="d-cf_', 'for="d-cf_'], $inputs);
            // "Saved ✓" right after the save round-trip (the controller flashes this toast).
            $flash     = session()->getFlashdata('toast');
            $justSaved = is_array($flash) && ($flash['msg'] ?? '') === 'Details saved';
            $status    = $agentFields
                ? '<span data-autosave-status data-saving="' . esc(lang('Tickets.sidebar.saving'), 'attr') . '" data-unsaved="' . esc(lang('Tickets.sidebar.unsaved'), 'attr') . '" aria-live="polite" class="text-[12px] ' . ($justSaved ? 'text-brand font-medium' : 'text-faint') . '">'
                    . ($justSaved ? th_icon('check', 'w-3.5 h-3.5 inline -mt-0.5') . ' ' . esc(lang('Tickets.sidebar.saved')) : esc(lang('Tickets.sidebar.savesAsYouGo'))) . '</span>'
                : '';
            $detailsCard = th_card(th_card_head(esc(lang('Tickets.sidebar.details')), $status)
                . '<div class="p-3.5 space-y-3">'
                . ($agentFields
                    ? '<form method="post" action="' . $base . '/fields" data-autosave class="space-y-3">' . csrf_field() . $inputs
                        // Shown once text has been typed; Enter also saves.
                        . '<div data-autosave-save hidden class="flex justify-end">' . th_btn(esc(lang('Tickets.sidebar.saveDetails')), 'type="submit"', 'brand') . '</div></form>'
                    : '')
                . $readOnly . '</div>');
        }

        // SLA panel
        $frDue = strtotime($t['fr_due']);
        $created = strtotime($t['created_at']);
        $responded = $t['responded_at'] ? strtotime($t['responded_at']) : null;
        if ($responded) {
            $fr = $responded <= $frDue ? 'met' : 'missed';
            $frLabel = $fr === 'met' ? lang('Tickets.sidebar.metEarly', [th_dur($frDue - $responded)]) : lang('Tickets.sidebar.missedBy', [th_dur($responded - $frDue)]);
            $frPct = 100;
        } else {
            $fr = time() > $frDue ? 'breached' : 'ok';
            $frLabel = $fr === 'breached' ? lang('Tickets.sidebar.breachedAgo', [th_dur(time() - $frDue)]) : lang('Tickets.sidebar.dueIn', [th_dur($frDue - time())]);
            $frPct = min(100, ((time() - $created) / max(1, $frDue - $created)) * 100);
        }
        echo th_card(th_card_head(esc(lang('Tickets.sidebar.serviceLevel')))
            . '<div class="p-3.5 space-y-3.5">'
            . '<div><div class="flex items-baseline justify-between"><span class="text-[12px] text-muted">' . esc(lang('Tickets.sidebar.firstResponse')) . '</span>'
            . '<span class="font-mono text-[12px] tick" style="color:' . TH_SLA_COLOR[$fr] . '">' . esc($frLabel) . '</span></div>'
            . '<div class="burn mt-1.5 rounded-full"><i style="width:' . $frPct . '%;background:' . TH_SLA_COLOR[$fr] . '"></i></div></div>'
            . '<div><div class="flex items-baseline justify-between"><span class="text-[12px] text-muted">' . esc(lang('Tickets.sidebar.resolution')) . '</span>'
            . '<span class="font-mono text-[12px] tick font-medium" style="color:' . th_sla_color($t) . '">' . th_sla_label($t) . '</span></div>'
            . '<div class="burn mt-1.5 rounded-full"><i style="width:' . $s['pct'] . '%;background:' . th_sla_color($t) . '"></i></div>'
            . '<div class="text-[11px] text-faint mt-1.5">' . esc(lang('Tickets.sidebar.target', [th_date($t['res_due']), $slaName])) . '</div></div>'
            . '</div>');
      ?>

      <?= th_card(th_card_head(esc(lang('Tickets.sidebar.requester')))
          . '<div class="p-3.5">'
          . '<div class="flex items-center gap-2.5">' . th_avatar($requester, 36)
          . '<div class="min-w-0"><div class="text-[14px] font-semibold text-ink truncate">' . esc($requester['name'] ?? '—') . '</div>'
          . '<div class="text-[12px] text-muted truncate">' . esc(($requester['title'] ?? '') . ' · ' . ($requester['dept'] ?? '')) . '</div></div></div>'
          . '<dl class="mt-3 space-y-1.5 text-[12px]">'
          . '<div class="flex gap-2"><dt class="text-faint w-[52px]">' . esc(lang('Tickets.sidebar.email')) . '</dt><dd class="text-ink-500 truncate">' . esc($requester['email'] ?? '—') . '</dd></div>'
          . '<div class="flex gap-2"><dt class="text-faint w-[52px]">' . esc(lang('Tickets.sidebar.phone')) . '</dt><dd class="text-ink-500 font-mono">' . esc($requester['phone'] ?? '—') . '</dd></div>'
          . '<div class="flex gap-2"><dt class="text-faint w-[52px]">' . esc(lang('Tickets.sidebar.site')) . '</dt><dd class="text-ink-500">' . esc($requester['site'] ?? '—') . '</dd></div></dl>'
          . '<button data-fetch-modal="' . site_url('app/users/' . $t['requester_id'] . '/history') . '" class="mt-3 w-full h-8 rounded-lg border border-line text-[13px] text-ink-500 hover:bg-canvas">'
          . esc(lang('Tickets.sidebar.history', [(int) $requesterCount])) . '</button></div>') ?>

      <?= th_card(th_card_head(esc(lang('Tickets.sidebar.properties')))
          . th_prop_row(esc(lang('Tickets.field.status')), $propForm('status', $t['status'], $statusOpts, lang('Tickets.field.status')))
          . th_prop_row(esc(lang('Tickets.field.priority')), $propForm('priority', $t['priority'], $priorityOpts, lang('Tickets.field.priority')))
          . th_prop_row(esc(lang('Tickets.field.type')), $propForm('type', $t['type'], $typeOpts, lang('Tickets.field.type')))
          . th_prop_row(esc(lang('Tickets.field.group')), $propForm('group', (string) ($t['group_id'] ?? ''), $groupOpts, lang('Tickets.field.group'), lang('Tickets.ticket.deletedGroup', [(string) (int) $t['group_id']])))
          . th_prop_row(esc(lang('Tickets.field.assignee')), $propForm('agent', (string) ($t['agent_id'] ?? ''), array_merge([['', lang('Tickets.unassigned')]], array_map(static fn ($a) => [$a['id'], $a['name']], $assignableAgents)), lang('Tickets.field.assignee'), $agentCurLabel))
          . th_prop_row(esc(lang('Tickets.field.category')), $propForm('category', (string) $t['category'], th_categories(), lang('Tickets.field.category'), lang('Tickets.ticket.notOffered', [$t['category']])))
          . th_prop_row(esc(lang('Tickets.field.problem')), $propForm('problem', (string) ($t['problem_id'] ?? ''), array_merge([['', lang('Tickets.none')]], array_map(static fn ($p) => [$p['id'], $p['code'] . ' — ' . mb_substr($p['title'], 0, 34)], $problems)), lang('Tickets.field.problem'), lang('Tickets.ticket.deletedProblem', [(string) (int) ($t['problem_id'] ?? 0)])))
          . (! empty($hasChanges)
              ? th_prop_row(esc(lang('Tickets.field.change')), $propForm('change', (string) ($t['change_id'] ?? ''), array_merge([['', lang('Tickets.none')]], array_map(static fn ($c) => [$c['id'], $c['code'] . ' — ' . mb_substr($c['title'], 0, 34)], $changes ?? [])), lang('Tickets.field.change'), lang('Tickets.ticket.deletedChange', [(string) (int) ($t['change_id'] ?? 0)])))
              : '')) ?>

      <?= $detailsCard ?>

      <?php
        // Cards with content render as cards; empty ones become one link each in
        // the "Add to this ticket" row below, opening the same modal the card's button would.
        $quick = [];
        // Translated text for HTML text ($tx) and attribute ($ta) contexts.
        $tx = static fn (string $key, array $args = []): string => esc(lang('Tickets.' . $key, $args));
        $ta = static fn (string $key, array $args = []): string => esc(lang('Tickets.' . $key, $args), 'attr');

        $tasksHtml = '';
        foreach ($tasks as $task) {
            $owner = $task['owner_id'] ? ($users[(int) $task['owner_id']] ?? null) : null;
            $tasksHtml .= '<div class="flex items-start gap-2.5 group">'
                . '<form method="post" action="' . $base . '/tasks/' . $task['id'] . '/toggle" class="min-w-0 flex-1">' . csrf_field()
                . '<label class="flex items-start gap-2.5 cursor-pointer">'
                . '<input type="checkbox" data-autosubmit ' . ($task['done'] ? 'checked' : '') . ' class="w-[15px] h-[15px] rounded-sm border-line mt-0.5 cursor-pointer shrink-0">'
                . '<span class="text-[13px] leading-snug ' . ($task['done'] ? 'line-through text-faint' : 'text-ink-500') . '">' . esc($task['title']) . '</span>'
                . '</label></form>'
                . ($owner ? th_avatar($owner, 20, 'shrink-0') : '')
                . '<form method="post" action="' . $base . '/tasks/' . $task['id'] . '/delete" class="shrink-0">' . csrf_field()
                . '<button type="submit" class="w-6 h-6 grid place-items-center rounded-md text-faint opacity-0 group-hover:opacity-100 focus-visible:opacity-100 hover:text-alert hover:bg-alert-50" title="' . $ta('tasks.remove') . '" aria-label="' . $ta('tasks.removeNamed', [$task['title']]) . '">' . th_icon('x', 'w-3 h-3') . '</button></form>'
                . '</div>';
        }
        if ($tasksHtml) {
            echo th_card(th_card_head($tx('tasks.title'), th_btn($tx('sidebar.add'), 'data-modal="addTask" aria-label="' . $ta('tasks.add') . '"', 'ghost', 'plus')) . '<div class="p-3.5 space-y-2">' . $tasksHtml . '</div>');
        } else {
            $quick[] = [$tx('tasks.add'), 'data-modal="addTask"', 'plus'];
        }

        $assetsHtml = '';
        foreach ($linkedAssets as $a) {
            $assetsHtml .= '<button data-fetch-modal="' . site_url('app/assets/' . $a['id'] . '/modal') . '" class="w-full flex items-center gap-2.5 p-2 rounded-lg border border-line hover:bg-canvas text-left">'
                . '<span class="text-faint">' . th_icon(TH_ASSET_ICON[$a['type']] ?? 'server', 'w-4 h-4') . '</span>'
                . '<span class="min-w-0"><span class="block text-[13px] font-medium text-ink truncate">' . esc($a['name']) . '</span>'
                . '<span class="block font-mono text-[11px] text-faint">' . esc($a['tag'] . ' · ' . $a['model']) . '</span></span></button>';
        }
        if ($assetsHtml) {
            echo th_card(th_card_head($tx('assets.title'), th_btn($tx('sidebar.link'), 'data-modal="linkAsset" aria-label="' . $ta('assets.addTitle') . '"', 'ghost', 'link')) . '<div class="p-3.5 space-y-2">' . $assetsHtml . '</div>');
        } else {
            $quick[] = [$tx('assets.add'), 'data-modal="linkAsset"', 'server'];
        }

        $linkHtml = '';
        foreach ($links as $l) {
            $linkHtml .= '<div class="flex items-center gap-2">'
                . '<i class="led ' . (TH_PRIORITY[$l['priority']]['dot'] ?? 'bg-dot-low') . '"></i>'
                . '<a href="' . site_url('app/tickets/' . $l['code']) . '" class="min-w-0 flex-1 hover:text-brand">'
                . '<span class="block text-[11px] text-faint">' . esc(th_t('Tickets.links.kind.' . $l['label'], $l['label'])) . '</span>'
                . '<span class="flex items-center gap-1.5"><span class="font-mono text-[11px] text-faint">' . esc($l['code']) . '</span>'
                . '<span class="text-[13px] text-ink truncate">' . esc($l['subject']) . '</span></span></a>'
                . '<form method="post" action="' . $base . '/links/' . $l['id'] . '/remove">' . csrf_field()
                . '<button type="submit" class="w-6 h-6 grid place-items-center rounded-md text-faint hover:text-alert hover:bg-alert-50" title="' . $ta('links.unlink') . '" aria-label="' . $ta('links.unlinkCode', [$l['code']]) . '">'
                . th_icon('x', 'w-3 h-3') . '</button></form>'
                . '</div>';
        }
        if ($linkHtml) {
            echo th_card(th_card_head($tx('links.title', [(string) count($links)]), th_btn($tx('sidebar.link'), 'data-modal="linkTicket" aria-label="' . $ta('links.addTitle') . '"', 'ghost', 'link'))
                . '<div class="p-3.5 space-y-2.5">' . $linkHtml . '</div>');
        } else {
            $quick[] = [$tx('links.add'), 'data-modal="linkTicket"', 'link'];
        }

        $timeHtml = '';
        foreach ($timeEntries as $e) {
            $mine = (int) $e['user_id'] === (int) $me['id'];
            $timeHtml .= '<div class="flex items-start gap-2">'
                . '<span class="font-mono text-[12px] text-ink w-[58px] shrink-0">' . th_minutes((int) $e['minutes']) . '</span>'
                . '<span class="min-w-0 flex-1"><span class="block text-[12px] text-ink-500 truncate">' . esc($e['who']) . '</span>'
                . '<span class="block text-[11px] text-faint">' . th_day($e['spent_on'])
                . ($e['note'] ? ' · ' . esc($e['note']) : '') . '</span></span>'
                . ($mine || $isAdmin
                    ? '<form method="post" action="' . $base . '/time/' . $e['id'] . '/delete">' . csrf_field()
                        . '<button type="submit" class="w-6 h-6 grid place-items-center rounded-md text-faint hover:text-alert hover:bg-alert-50" title="' . $ta('sidebar.remove') . '" aria-label="' . $ta('time.removeEntry', ['time' => th_minutes((int) $e['minutes']), 'who' => $e['who']]) . '">'
                        . th_icon('x', 'w-3 h-3') . '</button></form>'
                    : '')
                . '</div>';
        }
        if ($timeHtml) {
            echo th_card(
                th_card_head($tx('time.title'), '<span class="font-mono text-[13px] text-ink">' . th_minutes((int) $timeTotal) . '</span>')
                . '<div class="p-3.5 space-y-2.5">'
                . '<form method="post" action="' . $base . '/time" class="flex gap-1.5">' . csrf_field()
                . '<input name="spent" placeholder="' . $ta('time.spentPlaceholder') . '" required aria-label="' . $ta('time.spent') . '" class="w-[74px] h-8 px-2 rounded-lg border border-line text-[13px] placeholder:text-faint focus:border-brand">'
                . '<input name="note" placeholder="' . $ta('time.what') . '" aria-label="' . $ta('time.whatLabel') . '" class="flex-1 min-w-0 h-8 px-2 rounded-lg border border-line text-[13px] placeholder:text-faint focus:border-brand">'
                . '<input type="hidden" name="spent_on" value="' . date('Y-m-d') . '">'
                . '<button type="submit" class="h-8 px-2.5 rounded-lg border border-brand bg-brand hover:bg-brand-600 text-white text-[13px] font-semibold shrink-0">' . $tx('time.log') . '</button></form>'
                . $timeHtml . '</div>'
            );
        } else {
            $quick[] = [$tx('time.add'), 'data-modal="logTime"', 'clock'];
        }

        $watchHtml = '';
        foreach ($watchers as $w) {
            $watchHtml .= '<div class="flex items-center gap-2.5">'
                . th_avatar($w, 24)
                . '<span class="min-w-0 flex-1"><span class="block text-[13px] text-ink truncate">' . esc($w['name']) . '</span>'
                . '<span class="block text-[11px] text-faint truncate">' . esc($w['email']) . '</span></span>'
                . '<form method="post" action="' . $base . '/watchers/' . $w['id'] . '/remove">' . csrf_field()
                . '<button type="submit" class="w-7 h-7 grid place-items-center rounded-md text-faint hover:text-alert hover:bg-alert-50" title="' . $ta('watchers.stop', [$w['name']]) . '" aria-label="' . $ta('watchers.stop', [$w['name']]) . '">' . th_icon('x', 'w-3.5 h-3.5') . '</button></form>'
                . '</div>';
        }
        if ($watchHtml) {
            echo th_card(th_card_head($tx('watchers.title', [(string) count($watchers)]), th_btn($tx('sidebar.add'), 'data-modal="addWatcher" aria-label="' . $ta('watchers.add') . '"', 'ghost', 'plus'))
                . '<div class="p-3.5 space-y-2.5">' . $watchHtml . '</div>');
        } else {
            $quick[] = [$tx('watchers.add'), 'data-modal="addWatcher"', 'users'];
        }

        // Cc: addresses (account or not) copied on the requester's emails.
        $ccList ??= [];
        $ccHtml = '';
        foreach ($ccList as $c) {
            $ccHtml .= '<div class="flex items-center gap-2.5">'
                . '<span class="w-6 h-6 grid place-items-center rounded-full bg-canvas text-faint shrink-0">' . th_icon('mail', 'w-3.5 h-3.5') . '</span>'
                . '<span class="min-w-0 flex-1 text-[13px] text-ink truncate" title="' . esc($c['email'], 'attr') . '">' . esc($c['email']) . '</span>'
                . '<form method="post" action="' . $base . '/cc/remove">' . csrf_field()
                . '<input type="hidden" name="email" value="' . esc($c['email'], 'attr') . '">'
                . '<button type="submit" class="w-7 h-7 grid place-items-center rounded-md text-faint hover:text-alert hover:bg-alert-50" title="' . $ta('cc.remove', [$c['email']]) . '" aria-label="' . $ta('cc.remove', [$c['email']]) . '">' . th_icon('x', 'w-3.5 h-3.5') . '</button></form>'
                . '</div>';
        }
        if ($ccHtml) {
            echo th_card(th_card_head($tx('cc.title', [(string) count($ccList)]),
                count($ccList) < \App\Libraries\TicketCc::MAX ? th_btn($tx('sidebar.add'), 'data-modal="addCc" aria-label="' . $ta('cc.add') . '"', 'ghost', 'plus') : '')
                . '<div class="p-3.5 space-y-2.5">' . $ccHtml
                . '<p class="text-[11px] text-faint">' . $tx('cc.cardHint') . '</p></div>');
        } else {
            $quick[] = [$tx('cc.add'), 'data-modal="addCc"', 'mail'];
        }

        // One compact row for everything still empty.
        if ($quick) {
            $quickBtns = [];
            foreach ($quick as [$label, $attrs, $ic]) {
                $quickBtns[] ='<button type="button" ' . $attrs . ' class="inline-flex items-center gap-1 h-7 rounded-md text-[13px] font-medium text-brand hover:underline underline-offset-2">'
                    . th_icon($ic, 'w-3.5 h-3.5') . $label . '</button>';
            }
            echo th_card('<div class="px-3.5 py-2.5">'
                . '<h2 class="text-[11px] font-semibold uppercase tracking-[.09em] text-faint mb-1">' . $tx('sidebar.addToTicket') . '</h2>'
                . '<div class="flex flex-wrap items-center gap-x-2 gap-y-0.5">'
                . implode('<span class="text-faint" aria-hidden="true">·</span>', $quickBtns)
                . '</div></div>');
        }

        $tagsHtml = '';
        foreach ($tags as $tag) {
            // Pill with an inline remove: posts the tag back to the remove endpoint.
            $tagsHtml .= '<form method="post" action="' . $base . '/tags/remove" class="inline-flex items-center h-[20px] rounded-sm bg-chip text-[11px] text-muted font-mono pl-1.5">' . csrf_field()
                . '<input type="hidden" name="tag" value="' . esc($tag, 'attr') . '">' . esc($tag)
                . '<button type="submit" class="w-5 h-full grid place-items-center rounded-r text-faint hover:text-alert hover:bg-alert-50" title="' . $ta('tags.remove', [$tag]) . '" aria-label="' . $ta('tags.remove', [$tag]) . '">' . th_icon('x', 'w-2.5 h-2.5') . '</button></form>';
        }
        $tagsHtml = $tagsHtml ?: '<span class="text-[13px] text-muted">' . $tx('tags.none') . '</span>';
        echo th_card(th_card_head($tx('tags.title'), th_btn($tx('sidebar.add'), 'data-modal="addTag" aria-label="' . $ta('tags.add') . '"', 'ghost', 'plus')) . '<div class="p-3.5 flex flex-wrap gap-1.5">' . $tagsHtml . '</div>');
      ?>
    </div>
  </div>
</div>
<?= $this->endSection() ?>

<?= $this->section('modals') ?>
<template id="tpl-editSubject">
  <form method="post" action="<?= $base ?>/update" data-modal-title="<?= $ta('ticket.editSubject') ?>" data-submit="<?= $ta('save') ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="field" value="subject">
    <div><label for="m-subject" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= $tx('ticket.subject') ?><span class="text-alert"> *</span></label>
      <input id="m-subject" name="value" required value="<?= esc($t['subject'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
  </form>
</template>

<template id="tpl-addTask">
  <form method="post" action="<?= $base ?>/tasks" data-modal-title="<?= $ta('tasks.add') ?>" data-submit="<?= $ta('tasks.add') ?>">
    <?= csrf_field() ?>
    <div class="grid gap-3.5">
      <div><label for="m-task-title" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= $tx('tasks.what') ?><span class="text-alert"> *</span></label>
        <input id="m-task-title" name="title" required placeholder="<?= $ta('tasks.placeholder') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
      <div><label for="m-task-owner" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= $tx('tasks.owner') ?></label>
        <select id="m-task-owner" name="owner_id" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <option value=""><?= $tx('tasks.nobody') ?></option>
          <?php foreach ($assignableAgents as $a): ?><option value="<?= $a['id'] ?>"><?= esc($a['name']) ?></option><?php endforeach ?>
        </select></div>
    </div>
  </form>
</template>

<template id="tpl-linkTicket">
  <form method="post" action="<?= $base ?>/links" data-modal-title="<?= $ta('links.addTitle') ?>" data-modal-sub="<?= $ta('links.addSub') ?>" data-submit="<?= $ta('sidebar.link') ?>">
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <div><label for="m-link-kind" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= $tx('links.relationship') ?></label>
        <select id="m-link-kind" name="kind" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
          <option value="related"><?= $tx('links.related') ?></option>
          <option value="duplicate"><?= $tx('links.duplicate') ?></option>
          <option value="blocks"><?= $tx('links.blocks') ?></option>
        </select></div>
      <div><label for="m-link-code" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= $tx('links.code') ?><span class="text-alert"> *</span></label>
        <input id="m-link-code" name="code" required placeholder="INC-2093" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] font-mono focus:border-brand"></div>
    </div>
    <p class="text-[12px] text-faint mt-2"><?= $tx('links.hint') ?></p>
  </form>
</template>

<template id="tpl-addWatcher">
  <form method="post" action="<?= $base ?>/watchers" data-modal-title="<?= $ta('watchers.addTitle') ?>" data-modal-sub="<?= $ta('watchers.addSub') ?>" data-submit="<?= $ta('watchers.add') ?>">
    <?= csrf_field() ?>
    <div><label for="m-watcher" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= $tx('watchers.person') ?><span class="text-alert"> *</span></label>
      <select id="m-watcher" name="user_id" required class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
        <option value=""><?= $tx('watchers.choose') ?></option>
        <?php
          // Everyone active except the requester, who is already notified.
          $watching = array_column($watchers, 'id');
          foreach ($users as $u):
            if (! (int) $u['active'] || (int) $u['id'] === (int) $t['requester_id'] || in_array($u['id'], $watching)) {
                continue;
            }
        ?>
        <option value="<?= $u['id'] ?>"><?= esc($u['name']) ?><?= $u['dept'] ? ' — ' . esc($u['dept']) : '' ?></option>
        <?php endforeach ?>
      </select>
      <p class="text-[12px] text-faint mt-1"><?= $tx('watchers.hint') ?></p></div>
  </form>
</template>

<template id="tpl-addCc">
  <form method="post" action="<?= $base ?>/cc" data-modal-title="<?= $ta('cc.addTitle') ?>" data-modal-sub="<?= $ta('cc.addSub', [\App\Libraries\TicketCc::MAX]) ?>" data-submit="<?= $ta('cc.add') ?>">
    <?= csrf_field() ?>
    <div><label for="m-cc" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= $tx('cc.address') ?><span class="text-alert"> *</span></label>
      <input id="m-cc" name="email" required maxlength="2000" autocomplete="off" placeholder="<?= $ta('cc.placeholder') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] placeholder:text-faint focus:border-brand">
      <p class="text-[12px] text-faint mt-1"><?= $tx('cc.hint') ?></p></div>
  </form>
</template>

<template id="tpl-addTag">
  <form method="post" action="<?= $base ?>/tags" data-modal-title="<?= $ta('tags.add') ?>" data-submit="<?= $ta('tags.add') ?>">
    <?= csrf_field() ?>
    <div><label for="m-tag" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= $tx('tags.tag') ?><span class="text-alert"> *</span></label>
      <input id="m-tag" name="tag" required placeholder="<?= $ta('tags.placeholder') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
  </form>
</template>

<template id="tpl-linkAsset">
  <form method="post" action="<?= $base ?>/assets" data-modal-title="<?= $ta('assets.addTitle') ?>" data-submit="<?= $ta('assets.add') ?>">
    <?= csrf_field() ?>
    <div><label for="m-asset" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= $tx('assets.asset') ?></label>
      <select id="m-asset" name="asset_id" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px]">
        <?php foreach ($allAssets as $a): ?><option value="<?= $a['id'] ?>"><?= esc($a['name']) ?> — <?= esc($a['tag']) ?></option><?php endforeach ?>
      </select></div>
  </form>
</template>

<?php /* Same fields and endpoint as the inline form in the Time logged card, for when that card is folded away. */ ?>
<template id="tpl-logTime">
  <form method="post" action="<?= $base ?>/time" data-modal-title="<?= $ta('time.add') ?>" data-submit="<?= $ta('time.add') ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="spent_on" value="<?= date('Y-m-d') ?>">
    <div class="grid sm:grid-cols-[120px_1fr] gap-3.5">
      <div><label for="m-time-spent" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= $tx('time.spent') ?><span class="text-alert"> *</span></label>
        <input id="m-time-spent" name="spent" required placeholder="<?= $ta('time.spentPlaceholder') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] font-mono placeholder:text-faint focus:border-brand"></div>
      <div><label for="m-time-note" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= $tx('time.what') ?></label>
        <input id="m-time-note" name="note" placeholder="<?= $ta('time.whatPlaceholder') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] placeholder:text-faint focus:border-brand"></div>
    </div>
  </form>
</template>

<?php if (! empty($canTemplate)): ?>
<template id="tpl-saveTemplate">
  <form method="post" action="<?= $base ?>/save-template" data-modal-title="<?= $ta('template.title') ?>" data-modal-sub="<?= $ta('template.sub') ?>" data-submit="<?= $ta('template.save') ?>">
    <?= csrf_field() ?>
    <div><label for="m-tpl-name" class="block text-[12px] font-medium text-ink-500 mb-1.5"><?= $tx('template.name') ?><span class="text-alert"> *</span></label>
      <input id="m-tpl-name" name="name" required maxlength="100" value="<?= esc($t['subject'], 'attr') ?>" class="w-full h-9 px-2.5 rounded-lg border border-line text-[13px] focus:border-brand"></div>
    <p class="text-[12px] text-faint mt-2"><?= $tx('template.hint', [count($tasks)]) ?></p>
  </form>
</template>
<?php endif ?>

<?= th_markdown_css() ?>
<script src="<?= base_url('assets/js/editor.js') ?>" defer></script>
<script src="<?= base_url('assets/js/presence.js') ?>" defer></script>
<?= $this->endSection() ?>
