<?php /* New-ticket modal template, included by layouts/agent.php. Vars: requesters, groups, assignableAgents, ticketFields */ ?>
<template id="tpl-newTicket">
  <form method="post" action="<?= site_url('app/tickets') ?>" enctype="multipart/form-data" data-modal-title="New ticket" data-modal-sub="Raise on behalf of someone who called or walked up" data-modal-width="max-w-2xl" data-submit="Create ticket">
    <?= csrf_field() ?>
    <div class="grid sm:grid-cols-2 gap-3.5">
      <?php if (! empty($ticketTemplates)): ?>
      <?php
        // Injected as data so a small inline script (below) can fill the form without a round trip.
        $tplData = array_map(static fn ($tp) => [
            'id' => (int) $tp['id'], 'name' => $tp['name'], 'subject' => $tp['subject'], 'body' => $tp['body'],
            'type' => $tp['type'], 'priority' => $tp['priority'], 'category' => $tp['category'],
            'group_id' => $tp['group_id'] ? (int) $tp['group_id'] : '', 'agent_id' => $tp['agent_id'] ? (int) $tp['agent_id'] : '',
            'tasks' => json_decode((string) ($tp['tasks'] ?? '[]'), true) ?: [],
        ], $ticketTemplates);
      ?>
      <div class="sm:col-span-2 flex items-center gap-2.5 rounded-lg border border-brand-100 bg-brand-50 px-3 py-2">
        <span class="text-brand" aria-hidden="true"><?= th_icon('layers', 'w-4 h-4') ?></span>
        <label for="nt-template" class="text-[13px] font-medium text-ink-500 shrink-0">Start from template</label>
        <select id="nt-template" name="template_id" data-ticket-template data-templates="<?= esc(json_encode($tplData), 'attr') ?>" class="flex-1 min-w-0 h-8 rounded-lg border border-line bg-white text-[13px] text-ink pl-2.5">
          <option value="">Blank ticket</option>
          <?php foreach ($ticketTemplates as $tp): ?><option value="<?= $tp['id'] ?>"><?= esc($tp['name']) ?></option><?php endforeach ?>
        </select>
        <span data-template-tasks class="text-[12px] text-muted shrink-0 hidden"></span>
      </div>
      <?php endif ?>
      <div class="sm:col-span-2"><label for="nt-subject" class="block text-[12px] font-medium text-ink-500 mb-1.5">Subject<span class="text-alert"> *</span></label>
        <input id="nt-subject" name="subject" required placeholder="One line the requester would recognise" autocomplete="off"
          data-kb-suggest="<?= site_url('app/kb/suggest') ?>"
          class="w-full h-9 px-2.5 rounded-lg border border-line bg-white text-[13px] placeholder:text-faint focus:border-brand">
        <div data-kb-results class="mt-2 empty:mt-0"></div></div>

      <?php
        // Requester: no preselection, required, type-ahead over the people list
        // (filtered client-side by app.js, [data-person-picker]). The visible
        // input only searches; the chosen id goes in the hidden requester_id.
        $people = array_map(static fn ($u) => [
            'id' => (int) $u['id'], 'name' => (string) $u['name'], 'dept' => (string) ($u['dept'] ?? ''), 'email' => (string) ($u['email'] ?? ''),
        ], $requesters ?? []);
      ?>
      <div class="sm:col-span-2" data-person-picker data-people="<?= esc(json_encode($people), 'attr') ?>" data-people-url="<?= site_url('app/search?people=1') ?>">
        <div class="flex items-center justify-between gap-3 mb-1.5">
          <label for="nt-requester" class="block text-[12px] font-medium text-ink-500">Requester<span class="text-alert"> *</span></label>
          <?php if (! empty($isAdmin)): ?>
          <a href="<?= site_url('app/admin/people#open=addPerson') ?>" target="_blank" rel="noopener" class="text-[12px] font-medium text-brand hover:underline">+ Add person<span class="sr-only"> (opens Admin → People in a new tab)</span></a>
          <?php endif ?>
        </div>
        <div class="relative">
          <input id="nt-requester" type="text" required autocomplete="off" spellcheck="false" data-person-input
            role="combobox" aria-expanded="false" aria-controls="nt-requester-list" aria-autocomplete="list" aria-describedby="nt-requester-hint"
            placeholder="Search by name, department or email"
            class="w-full h-9 px-2.5 rounded-lg border border-line bg-white text-[13px] placeholder:text-faint focus:border-brand">
          <input type="hidden" name="requester_id" value="" data-person-value>
          <div id="nt-requester-list" role="listbox" aria-label="People" hidden
            class="absolute z-10 left-0 right-0 top-full mt-1 max-h-[240px] overflow-y-auto bg-white border border-line rounded-lg shadow-pop p-1"></div>
        </div>
        <p id="nt-requester-hint" class="text-[12px] text-faint mt-1"><?= ! empty($isAdmin) ? 'Not in the list? Add them with “+ Add person”; the list refreshes when you come back to this tab.' : 'Not in the list? Ask an administrator to add them under Admin → People.' ?></p>
      </div>

      <div class="sm:col-span-2"><label for="nt-body" class="block text-[12px] font-medium text-ink-500 mb-1.5">Description<span class="text-alert"> *</span></label>
        <textarea id="nt-body" name="body" rows="4" required placeholder="What happened, what they have already tried, and what good looks like." class="w-full px-2.5 py-2 rounded-lg border border-line text-[13px] leading-relaxed placeholder:text-faint focus:border-brand"></textarea></div>
      <div class="sm:col-span-2"><label for="nt-files" class="block text-[12px] font-medium text-ink-500 mb-1.5">Attachments</label>
        <input id="nt-files" type="file" name="files[]" multiple aria-describedby="nt-files-hint" class="w-full text-[13px] text-muted file:mr-3 file:h-8 file:px-3 file:rounded-lg file:border file:border-line file:bg-white file:text-[13px] file:font-medium file:text-ink-500 file:cursor-pointer">
        <p id="nt-files-hint" class="text-[12px] text-faint mt-1">Up to 10 MB each — images, PDF, Office, logs, zip.</p></div>

      <div class="sm:col-span-2 pt-1 -mb-1 text-[11px] font-semibold uppercase tracking-[.09em] text-faint">Classification</div>
      <div><label for="nt-source" class="block text-[12px] font-medium text-ink-500 mb-1.5">Source</label>
        <select id="nt-source" name="source" class="w-full h-9 px-2.5 rounded-lg border border-line bg-white text-[13px]">
          <?php foreach (TH_SOURCES as $s): ?><option><?= $s ?></option><?php endforeach ?>
        </select></div>
      <div><label for="nt-type" class="block text-[12px] font-medium text-ink-500 mb-1.5">Type</label>
        <select id="nt-type" name="type" class="w-full h-9 px-2.5 rounded-lg border border-line bg-white text-[13px]">
          <option>Incident</option><option>Service request</option>
        </select></div>
      <div><label for="nt-category" class="block text-[12px] font-medium text-ink-500 mb-1.5">Category</label>
        <select id="nt-category" name="category" class="w-full h-9 px-2.5 rounded-lg border border-line bg-white text-[13px]">
          <?php foreach (TH_CATEGORIES as $c): ?><option><?= $c ?></option><?php endforeach ?>
        </select></div>
      <div><label for="nt-priority" class="block text-[12px] font-medium text-ink-500 mb-1.5">Priority</label>
        <select id="nt-priority" name="priority" class="w-full h-9 px-2.5 rounded-lg border border-line bg-white text-[13px]">
          <option>Urgent</option><option>High</option><option selected>Medium</option><option>Low</option>
        </select></div>
      <div><label for="nt-group" class="block text-[12px] font-medium text-ink-500 mb-1.5">Group</label>
        <select id="nt-group" name="group_id" class="w-full h-9 px-2.5 rounded-lg border border-line bg-white text-[13px]">
          <option value="">Automatic — route by rules</option>
          <?php foreach ($groups as $g): ?><option value="<?= $g['id'] ?>"><?= esc($g['name']) ?></option><?php endforeach ?>
        </select></div>
      <div><label for="nt-agent" class="block text-[12px] font-medium text-ink-500 mb-1.5">Assign to</label>
        <select id="nt-agent" name="agent_id" class="w-full h-9 px-2.5 rounded-lg border border-line bg-white text-[13px]">
          <option value="">Leave unassigned</option>
          <?php foreach ($assignableAgents as $a): ?><option value="<?= $a['id'] ?>"><?= esc($a['name']) ?></option><?php endforeach ?>
        </select></div>

      <?php
        // Custom fields last. Root cause is not known when a ticket is raised, so
        // it is left for the ticket page (unless an admin made it required).
        $createFields = array_values(array_filter($ticketFields ?? [], static fn ($tf) => (int) $tf['agents'] === 1
            && ! ((int) $tf['required'] !== 1 && mb_strtolower(trim((string) $tf['label'])) === 'root cause')));
      ?>
      <?php if ($createFields): ?>
      <div class="sm:col-span-2 pt-1 -mb-1 text-[11px] font-semibold uppercase tracking-[.09em] text-faint">More details</div>
      <?php foreach ($createFields as $tf): ?>
        <?php if ($tf['type'] === 'Paragraph'): ?><div class="sm:col-span-2"><?= th_custom_field($tf) ?></div>
        <?php else: ?><?= th_custom_field($tf) ?><?php endif ?>
      <?php endforeach ?>
      <?php endif ?>
    </div>
  </form>
</template>
<?php if (! empty($ticketTemplates)): ?>
<script<?= \App\Libraries\Csp::attr() ?>>
/* "Start from template": the modal is cloned from the template above on open, so this is
   delegated. Picking one fills subject/body/type/priority/category/group/assignee; the task
   list is added server-side from template_id when the ticket is created. */
document.addEventListener('change', function (e) {
  var sel = e.target;
  if (!sel.matches || !sel.matches('select[data-ticket-template]')) return;
  var form = sel.closest('form');
  var list = JSON.parse(sel.dataset.templates || '[]');
  var t = list.find(function (x) { return String(x.id) === sel.value; });
  var hint = form.querySelector('[data-template-tasks]');
  if (!t) { if (hint) hint.classList.add('hidden'); return; }
  var set = function (name, value) {
    var el = form.querySelector('[name="' + name + '"]');
    if (!el) return;
    if (el.tagName === 'SELECT') {
      var has = Array.prototype.some.call(el.options, function (o) { return o.value === String(value); });
      if (has) el.value = String(value);
    } else {
      el.value = value;
    }
    el.dispatchEvent(new Event('input', { bubbles: true }));
  };
  set('subject', t.subject); set('body', t.body); set('type', t.type); set('priority', t.priority);
  set('category', t.category); set('group_id', t.group_id); set('agent_id', t.agent_id);
  if (hint) {
    hint.textContent = t.tasks.length ? '+ ' + t.tasks.length + ' task' + (t.tasks.length === 1 ? '' : 's') : '';
    hint.classList.toggle('hidden', !t.tasks.length);
  }
});
</script>
<?php endif ?>
