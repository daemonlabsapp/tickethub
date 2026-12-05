/* TicketHub client runtime — modals, palette, toasts, bulk bar, composer. */
(function () {
  'use strict';

  const $ = (s, el) => (el || document).querySelector(s);
  const $$ = (s, el) => Array.from((el || document).querySelectorAll(s));
  const modalRoot = $('#modalRoot');

  /* Every background fetch must go through this. The header value has to be
     exactly XMLHttpRequest — that is what CodeIgniter's isAJAX() looks for, and
     it is how the framework knows not to record the URL as "previous". Fetch a
     fragment without it and the next redirect()->back() lands the browser on a
     bare, layout-less modal body. */
  const fetchFragment = (url) => fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });

  /* ---------- toast ---------- */
  const ICON_OK = '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>';
  const ICON_WARN = '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M10.3 3.7 1.9 18a2 2 0 0 0 1.7 3h16.8a2 2 0 0 0 1.7-3L13.7 3.7a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/></svg>';

  function toast(msg, kind) {
    kind = kind || 'ok';
    // Emphasis stays dark-on-light / raised-on-dark in both themes (bg-ink flips
    // to near-white in dark mode); amber always carries dark text.
    const tones = { ok: 'bg-emphasis text-on-emphasis', warn: 'bg-signal-400 text-on-signal', bad: 'bg-alert text-white' };
    const el = document.createElement('div');
    el.className = 'pop-in flex items-center gap-2 h-10 px-3.5 rounded-xl shadow-pop text-[13px] font-medium ' + (tones[kind] || tones.ok);
    el.setAttribute('role', kind === 'bad' ? 'alert' : 'status');
    el.innerHTML = (kind === 'ok' ? ICON_OK : ICON_WARN) + '<span></span>';
    el.lastChild.textContent = msg;
    $('#toastRoot').appendChild(el);
    setTimeout(() => {
      el.style.opacity = '0';
      el.style.transform = 'translateY(6px)';
      setTimeout(() => el.remove(), 200);
    }, 2800);
  }
  window.thToast = toast;
  if (window.TH && TH.toast) toast(TH.toast.msg, TH.toast.kind);

  /* ---------- anchored popovers ----------
     One shared helper for the queue row menu, the notifications panel and the
     account menu. One open at a time, anchored to its trigger (flips when there
     is no room), closed by an outside click, Escape or focus leaving it, and
     focus goes back to the trigger. Menus (role="menuitem" inside) get ↑/↓/Home/
     End between items. Forms and confirmations stay in the centred modal.

     Triggers:
       data-popover="NAME"        clone <template id="tpl-NAME">
       data-fetch-popover="URL"   fetch a server-rendered fragment
       data-row-menu='{json}'     queue row actions (built here)
     Options on the trigger: data-popover-place="below-start|below-end|above-start|above-end",
     data-popover-width="380", data-popover-role="menu|dialog", data-popover-label. */
  let pop = null;

  function popItems() {
    return pop ? $$('[role="menuitem"]', pop.el).filter((el) => !el.disabled && el.offsetParent !== null) : [];
  }

  function closePopover(refocus) {
    if (!pop) return;
    const p = pop;
    pop = null;
    p.el.remove();
    p.trigger.setAttribute('aria-expanded', 'false');
    if (refocus && document.contains(p.trigger)) p.trigger.focus();
  }

  function placePopover() {
    if (!pop) return;
    const r = pop.trigger.getBoundingClientRect();
    const el = pop.el;
    const gap = 6;
    const edge = 8;
    const w = el.offsetWidth;
    const h = el.offsetHeight;
    const [side, align] = pop.place.split('-');
    let left = align === 'end' ? r.right - w : r.left;
    left = Math.max(edge, Math.min(left, window.innerWidth - w - edge));
    const below = r.bottom + gap;
    const above = r.top - gap - h;
    let top = side === 'above' ? above : below;
    if (side === 'above' && top < edge && below + h <= window.innerHeight - edge) top = below;
    if (side !== 'above' && top + h > window.innerHeight - edge && above >= edge) top = above;
    top = Math.max(edge, top);
    el.style.left = left + 'px';
    el.style.top = top + 'px';
  }

  function focusPopover() {
    if (!pop) return;
    const first = popItems()[0];
    if (first) {
      first.focus({ preventScroll: true });
      return;
    }
    // Panels (not menus) take focus themselves, so screen readers announce
    // the label and Tab starts at the first control inside.
    pop.el.tabIndex = -1;
    pop.el.focus({ preventScroll: true });
  }

  function popoverOptions(trigger) {
    const d = trigger.dataset;
    return {
      place: d.popoverPlace || 'below-start',
      width: d.popoverWidth ? d.popoverWidth + 'px' : '',
      role: d.popoverRole || '',
      label: d.popoverLabel || '',
    };
  }

  /* Opens (or, from the same trigger, toggles shut). Returns the panel element. */
  function openPopover(trigger, content, opts) {
    opts = opts || {};
    if (pop && pop.trigger === trigger) {
      closePopover(true);
      return null;
    }
    closePopover(false);
    const el = document.createElement('div');
    el.id = 'thPopover';
    el.className = 'fixed z-85 bg-white border border-line rounded-xl shadow-pop pop-in overflow-hidden focus:outline-none';
    el.style.maxWidth = 'calc(100vw - 16px)';
    if (opts.width) el.style.width = opts.width;
    if (opts.role) el.setAttribute('role', opts.role);
    if (opts.label) el.setAttribute('aria-label', opts.label);
    if (typeof content === 'string') el.innerHTML = content;
    else el.appendChild(content);
    document.body.appendChild(el);
    trigger.setAttribute('aria-expanded', 'true');
    trigger.setAttribute('aria-controls', el.id);
    pop = { el, trigger, place: opts.place || 'below-start' };
    placePopover();
    if (window.thTheme) window.thTheme.sync();
    focusPopover();
    return el;
  }

  function openTemplatePopover(trigger) {
    const tpl = $('#tpl-' + trigger.dataset.popover);
    if (!tpl) return;
    openPopover(trigger, tpl.content.firstElementChild.cloneNode(true), popoverOptions(trigger));
  }

  function openFetchPopover(trigger) {
    const el = openPopover(trigger, '<p class="px-4 py-6 text-center text-[13px] text-muted">Loading…</p>', popoverOptions(trigger));
    if (!el) return;
    el.setAttribute('aria-busy', 'true');
    fetchFragment(trigger.dataset.fetchPopover)
      .then((r) => {
        if (!r.ok) {
          throw new Error(r.status === 401 || r.status === 403 ? 'Your session may have expired — reload the page' : 'The server answered ' + r.status);
        }
        return r.text();
      })
      .then((html) => {
        if (!pop || pop.el !== el) return; // closed or replaced meanwhile
        el.innerHTML = html;
        el.removeAttribute('aria-busy');
        placePopover();
        focusPopover();
      })
      .catch((err) => {
        if (pop && pop.el === el) closePopover(false);
        toast((err && err.message && !/fetch/i.test(err.message)) ? err.message : 'Could not load that — check your connection and try again', 'bad');
      });
  }

  // Outside click / tap closes without stealing focus from what was clicked.
  document.addEventListener('pointerdown', (e) => {
    if (pop && !pop.el.contains(e.target) && !pop.trigger.contains(e.target)) closePopover(false);
  }, true);
  // Tabbing out of it closes it too.
  document.addEventListener('focusin', (e) => {
    if (pop && !pop.el.contains(e.target) && !pop.trigger.contains(e.target)) closePopover(false);
  });
  window.addEventListener('resize', placePopover);
  document.addEventListener('scroll', placePopover, true);
  // Arrow keys between menu items; Tab leaves a pure menu (focus returns to the
  // trigger first, so the browser then moves on to the control after it).
  document.addEventListener('keydown', (e) => {
    if (!pop || !pop.el.contains(e.target)) return;
    const items = popItems();
    if (!items.length) return;
    const i = items.indexOf(document.activeElement);
    let n = null;
    if (e.key === 'ArrowDown') n = (i + 1) % items.length;
    else if (e.key === 'ArrowUp') n = (i <= 0 ? items.length : i) - 1;
    else if (e.key === 'Home') n = 0;
    else if (e.key === 'End') n = items.length - 1;
    else if (e.key === 'Tab' && pop.el.getAttribute('role') === 'menu') closePopover(true);
    if (n !== null) {
      e.preventDefault();
      items[n].focus();
    }
  });
  // Row-menu kebabs are rendered by the queue view; announce them as menu buttons.
  $$('[data-row-menu]').forEach((b) => {
    b.setAttribute('aria-haspopup', 'menu');
    b.setAttribute('aria-expanded', 'false');
  });

  /* ---------- modal shell ---------- */
  function closeModal() {
    modalRoot.innerHTML = '';
  }

  /* pin: hold the dialog at a fixed height from the top (palette), so it does
     not jump as its content grows or shrinks. */
  function openModalShell(title, sub, width, bodyNode, footerHTML, pin) {
    closePopover(false);
    modalRoot.innerHTML =
      '<div class="fixed inset-0 z-80 flex items-start justify-center p-4 sm:p-8 overflow-y-auto">' +
      '<div data-modal-backdrop class="fixed inset-0 bg-ink/40 backdrop-blur-[2px]"></div>' +
      '<div role="dialog" aria-modal="true" aria-labelledby="modalTitle" class="relative w-full ' + (width || 'max-w-lg') + ' bg-white rounded-2xl shadow-pop pop-in ' +
      (pin ? 'mt-[calc(12vh-1rem)] sm:mt-[calc(12vh-2rem)]' : 'my-auto') + '">' +
      '<div class="flex items-start gap-3 px-5 py-4 border-b border-line">' +
      '<div class="flex-1"><h2 id="modalTitle" class="font-display text-[20px] font-semibold"></h2>' +
      '<p class="text-[13px] text-muted mt-0.5 hidden"></p></div>' +
      '<button data-close-modal class="w-8 h-8 -mr-1 grid place-items-center rounded-lg text-faint hover:bg-canvas hover:text-ink" aria-label="Close">' +
      '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg></button></div>' +
      // These carry shell-specific names: a fetched fragment may itself have
      // data-modal-footer, and it sits earlier in the DOM — querying the generic
      // attribute would overwrite the fragment's own content with the footer.
      '<div class="px-5 py-4" data-shell-body></div>' +
      '<div class="hidden items-center gap-2 px-5 py-3.5 border-t border-line bg-canvas rounded-b-2xl" data-shell-footer></div>' +
      '</div></div>';

    $('h2', modalRoot).textContent = title || '';
    if (sub) {
      const p = $('p', modalRoot);
      p.textContent = sub;
      p.classList.remove('hidden');
    }
    $('[data-shell-body]', modalRoot).appendChild(bodyNode);
    const isDataEntry = bodyNode.tagName === 'FORM' || !!bodyNode.querySelector('form[data-primary]');
    const backdrop = $('[data-modal-backdrop]', modalRoot);
    if (isDataEntry) {
      // Guarded: outside click does not close it, so a stray click never costs
      // someone a half-written ticket. It nudges the dialog instead of doing
      // nothing, so the click still reads as "seen", not "broken".
      backdrop.addEventListener('click', () => {
        const dialog = $('[role="dialog"]', modalRoot);
        if (!dialog) return;
        dialog.classList.remove('shake-no');
        void dialog.offsetWidth;
        dialog.classList.add('shake-no');
      });
    } else {
      backdrop.setAttribute('data-close-modal', '');
    }
    if (footerHTML) {
      const f = $('[data-shell-footer]', modalRoot);
      f.innerHTML = footerHTML;
      f.classList.remove('hidden');
      f.classList.add('flex');
    }
    const first = $('[data-shell-body] input:not([type=hidden]), [data-shell-body] textarea, [data-shell-body] select', modalRoot);
    if (first) setTimeout(() => first.focus(), 40);
  }

  /* Open a modal from a <template id="tpl-NAME">.
     Root may be a <form>, or a <div> wrapping a primary form (form[data-primary]) plus sibling forms. */
  function openTemplateModal(name) {
    const tpl = $('#tpl-' + name);
    if (!tpl) return;
    const node = tpl.content.firstElementChild.cloneNode(true);
    const primary = node.tagName === 'FORM' ? node : $('form[data-primary]', node);
    const footer = primary
      ? '<button type="button" data-close-modal class="h-9 px-3.5 rounded-lg border border-line text-[13px] font-medium text-ink-500 hover:bg-white">Cancel</button>' +
        '<button type="button" data-submit-modal class="h-9 px-3.5 rounded-lg bg-brand hover:bg-brand-600 text-white text-[13px] font-semibold">' + (node.dataset.submit || primary.dataset.submit || 'Save') + '</button>'
      : '';
    openModalShell(node.dataset.modalTitle, node.dataset.modalSub, node.dataset.modalWidth, node, footer, 'modalPin' in node.dataset);
    bindKbSuggest(modalRoot);
    bindPersonPicker(modalRoot);
    if (name === 'palette') initPalette();
  }

  /* Fetch server-rendered modal fragment. Fragment root carries data-modal-title etc.
     A non-2xx answer (expired session, missing record) or a network failure is
     said out loud rather than swallowed — a click that does nothing reads as a bug. */
  function openFetchModal(url) {
    fetchFragment(url)
      .then((r) => {
        if (!r.ok) {
          const why = r.status === 401 || r.status === 403 ? 'Your session may have expired — reload the page'
            : r.status === 404 ? 'That record no longer exists'
            : 'The server answered ' + r.status;
          throw new Error(why);
        }
        return r.text();
      })
      .then((html) => {
        const wrap = document.createElement('div');
        wrap.innerHTML = html.trim();
        const node = wrap.firstElementChild;
        if (!node) {
          toast('Nothing came back to show', 'warn');
          return;
        }
        const isForm = node.tagName === 'FORM';
        const footer = node.dataset.modalFooter ||
          (isForm
            ? '<button type="button" data-close-modal class="h-9 px-3.5 rounded-lg border border-line text-[13px] font-medium text-ink-500 hover:bg-white">Cancel</button>' +
              '<button type="button" data-submit-modal class="h-9 px-3.5 rounded-lg bg-brand hover:bg-brand-600 text-white text-[13px] font-semibold">' + (node.dataset.submit || 'Save') + '</button>'
            : '');
        openModalShell(node.dataset.modalTitle, node.dataset.modalSub, node.dataset.modalWidth, node, footer);
        initLiveSearch();
      })
      .catch((err) => {
        toast((err && err.message && !/fetch/i.test(err.message)) ? err.message : 'Could not load that — check your connection and try again', 'bad');
      });
  }

  /* Copy-to-clipboard for <button data-copy="text">: Share links and the like.
     Falls back to a hidden textarea + execCommand where the async API is unavailable (http, old browsers). */
  function copyText(text) {
    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(text);
    }
    return new Promise((resolve, reject) => {
      const ta = document.createElement('textarea');
      ta.value = text;
      ta.setAttribute('readonly', '');
      ta.style.position = 'fixed';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      let ok = false;
      try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
      ta.remove();
      ok ? resolve() : reject(new Error('copy failed'));
    });
  }

  /* Live search inside a picker dialog (merge, problem linking) — re-renders
     only the result list, so search and suggestions share one server code path. */
  function initLiveSearch() {
    const input = $('[data-live-search]', modalRoot);
    const list = $('[data-live-results]', modalRoot);
    if (!input || !list) return;
    const caption = $('[data-live-caption]', modalRoot);
    let seq = 0;
    let timer = null;

    const run = () => {
      const mine = ++seq;
      const q = input.value.trim();
      if (caption) caption.textContent = q ? caption.dataset.search : caption.dataset.suggest;
      fetchFragment(input.dataset.liveSearch + (input.dataset.liveSearch.includes('?') ? '&' : '?') + 'list=1&q=' + encodeURIComponent(q))
        .then((r) => r.text())
        .then((html) => {
          if (mine !== seq) return;
          list.innerHTML = html;
        });
    };

    input.addEventListener('input', () => {
      clearTimeout(timer);
      timer = setTimeout(run, 180);
    });
    // Enter should filter, not submit a half-finished choice.
    input.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        clearTimeout(timer);
        run();
      }
    });
  }

  /* Confirmation modal for destructive forms: <form data-confirm="msg" data-confirm-label="Delete"> */
  function openConfirmModal(form) {
    // A form inside a popover (row menu "Delete") would leave the document when
    // the popover closes, and a detached form cannot submit: park it, hidden.
    if (pop && pop.el.contains(form)) {
      form.hidden = true;
      document.body.appendChild(form);
    }
    const body = document.createElement('p');
    body.className = 'text-[14px] text-muted leading-relaxed';
    body.textContent = form.dataset.confirm;
    openModalShell(
      form.dataset.confirmTitle || 'Are you sure?',
      '',
      'max-w-md',
      body,
      '<button type="button" data-close-modal class="h-9 px-3.5 rounded-lg border border-line text-[13px] font-medium hover:bg-white">Cancel</button>' +
        '<button type="button" data-confirm-yes class="h-9 px-3.5 rounded-lg bg-alert text-white text-[13px] font-semibold hover:bg-alert-600"></button>'
    );
    // The label is text, never markup.
    $('[data-confirm-yes]', modalRoot).textContent = form.dataset.confirmLabel || 'Confirm';
    // Keyboard users land on the safe choice.
    setTimeout(() => {
      const cancel = $('[data-shell-footer] [data-close-modal]', modalRoot);
      if (cancel) cancel.focus();
    }, 40);
    $('[data-confirm-yes]', modalRoot).addEventListener('click', () => {
      form.dataset.confirmed = '1';
      closeModal();
      form.submit();
    });
  }

  /* ---------- command palette ----------
     ARIA combobox: focus stays in the input, ↑/↓ move the active option
     (aria-activedescendant), Enter opens it (the first one by default), and
     results are grouped under the endpoint's `group` headings. Enter pressed
     while a search is still in flight opens the top hit once it lands. */
  function initPalette() {
    const input = $('#paletteInput', modalRoot);
    const results = $('#paletteResults', modalRoot);
    if (!input || !results) return;
    const empty = $('[data-palette-empty]', modalRoot);
    const status = $('[data-palette-status]', modalRoot);
    const url = input.dataset.paletteUrl;
    if (!input.hasAttribute('aria-label')) input.setAttribute('aria-label', input.placeholder);
    let seq = 0;
    let timer = null;
    let pending = false;
    let openWhenReady = false;
    let options = [];
    let active = -1;

    function setActive(i) {
      if (!options.length) {
        active = -1;
        input.removeAttribute('aria-activedescendant');
        return;
      }
      active = (i + options.length) % options.length;
      options.forEach((o, k) => {
        const on = k === active;
        o.setAttribute('aria-selected', on ? 'true' : 'false');
        o.classList.toggle('bg-brand-50', on);
        o.classList.toggle('ring-1', on);
        o.classList.toggle('ring-brand-100', on);
      });
      input.setAttribute('aria-activedescendant', options[active].id);
      options[active].scrollIntoView({ block: 'nearest' });
    }

    function go(option, newTab) {
      if (!option) return;
      if (newTab) window.open(option.href, '_blank', 'noopener');
      else window.location.href = option.href;
    }

    function render(items, q) {
      options = [];
      results.innerHTML = '';
      const groups = [];
      items.forEach((h) => {
        const name = h.group || 'Results';
        let g = groups.find((x) => x.name === name);
        if (!g) groups.push((g = { name, items: [] }));
        g.items.push(h);
      });
      groups.forEach((g, gi) => {
        const wrap = document.createElement('div');
        wrap.setAttribute('role', 'group');
        const head = document.createElement('div');
        head.id = 'palGroup' + gi;
        head.setAttribute('role', 'presentation');
        head.className = 'px-3 pt-2.5 pb-1 text-[11px] font-semibold uppercase tracking-[.09em] text-faint';
        head.textContent = g.name;
        wrap.setAttribute('aria-labelledby', head.id);
        wrap.appendChild(head);
        g.items.forEach((h) => {
          const idx = options.length;
          const a = document.createElement('a');
          a.id = 'palOpt' + idx;
          a.href = h.url;
          a.tabIndex = -1;
          a.setAttribute('role', 'option');
          a.setAttribute('aria-selected', 'false');
          a.className = 'w-full flex items-center gap-3 px-3 h-11 rounded-lg text-left';
          // The icon is server-built SVG; label and meta are text, never markup.
          a.innerHTML = '<span class="text-faint shrink-0" aria-hidden="true">' + (h.icon || '') + '</span>' +
            '<span class="text-[13px] text-ink truncate flex-1" data-label></span>' +
            '<span class="font-mono text-[11px] text-faint shrink-0" data-meta></span>';
          $('[data-label]', a).textContent = h.label;
          $('[data-meta]', a).textContent = h.meta || '';
          a.addEventListener('mousemove', () => {
            if (active !== idx) setActive(idx);
          });
          wrap.appendChild(a);
          options.push(a);
        });
        results.appendChild(wrap);
      });
      if (empty) {
        empty.textContent = items.length ? '' : 'Nothing matches "' + q + '".';
        empty.classList.toggle('hidden', !!items.length);
      }
      if (status) status.textContent = items.length ? items.length + (items.length === 1 ? ' result' : ' results') : 'No results';
      setActive(0);
      if (openWhenReady) {
        openWhenReady = false;
        go(options[0]);
      }
    }

    function search(q) {
      const mine = ++seq;
      pending = true;
      fetchFragment(url + '?q=' + encodeURIComponent(q))
        .then((r) => r.json())
        .then((items) => {
          if (mine !== seq) return;
          pending = false;
          render(items, q);
        })
        .catch(() => {
          if (mine === seq) pending = false;
        });
    }

    search('');
    input.addEventListener('input', () => {
      clearTimeout(timer);
      pending = true;
      timer = setTimeout(() => search(input.value), 120);
    });
    input.addEventListener('keydown', (e) => {
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        if (options.length) setActive(active + (e.key === 'ArrowDown' ? 1 : -1));
      } else if (e.key === 'Enter') {
        e.preventDefault();
        if (pending) {
          openWhenReady = true; // the list on screen is stale; take the fresh top hit
          return;
        }
        go(options[active], e.ctrlKey || e.metaKey);
      }
    });
  }

  /* ---------- knowledge deflection ----------
     Suggest articles as a subject is typed, on both the portal form and the
     agent modal. Delegated + re-scanned on modal open, since the agent form
     only exists once the template is cloned. */
  function bindKbSuggest(root) {
    $$('[data-kb-suggest]', root || document).forEach((input) => {
      if (input.dataset.kbBound) return;
      input.dataset.kbBound = '1';
      const box = input.parentNode.querySelector('[data-kb-results]');
      if (!box) return;
      let seq = 0;
      let timer = null;

      const run = () => {
        const mine = ++seq;
        const q = input.value.trim();
        if (q.length < 4) {
          box.innerHTML = '';
          return;
        }
        fetchFragment(input.dataset.kbSuggest + '?q=' + encodeURIComponent(q))
          .then((r) => r.text())
          .then((html) => {
            if (mine === seq) box.innerHTML = html;
          })
          .catch(() => {});
      };

      input.addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(run, 250);
      });
    });
  }
  bindKbSuggest();

  /* ---------- person picker (new-ticket requester) ----------
     <div data-person-picker data-people='[{id,name,dept,email}]' data-people-url>
       <input data-person-input role="combobox" required> <input type="hidden" data-person-value>
       <div role="listbox">
     Type to filter the list client-side; ↑/↓ and Enter (or a click) pick one.
     The visible input stays invalid until a real person is chosen, so the form
     cannot be sent with typed-but-unmatched text. The list is re-read from
     data-people-url when the tab regains focus (someone added in another tab). */
  function bindPersonPicker(root) {
    $$('[data-person-picker]', root || document).forEach((box) => {
      if (box.dataset.pickerBound) return;
      box.dataset.pickerBound = '1';
      const input = $('[data-person-input]', box);
      const value = $('[data-person-value]', box);
      const list = $('[role="listbox"]', box);
      if (!input || !value || !list) return;
      let people = [];
      try { people = JSON.parse(box.dataset.people || '[]'); } catch (e) { people = []; }
      let shown = [];
      let active = -1;
      const MAX = 50;
      const label = (p) => p.name + (p.dept ? ' — ' + p.dept : '');
      const NEED = 'Choose the requester from the list';

      function validity() {
        input.setCustomValidity(value.value || !input.value.trim() ? '' : NEED);
      }

      function setActive(i) {
        const opts = $$('[role="option"]', list);
        if (!opts.length) {
          active = -1;
          input.removeAttribute('aria-activedescendant');
          return;
        }
        active = (i + opts.length) % opts.length;
        opts.forEach((o, k) => {
          o.setAttribute('aria-selected', k === active ? 'true' : 'false');
          o.classList.toggle('bg-brand-50', k === active);
        });
        input.setAttribute('aria-activedescendant', opts[active].id);
        opts[active].scrollIntoView({ block: 'nearest' });
      }

      function close() {
        list.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        active = -1;
      }

      function render() {
        const terms = input.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
        const all = people.filter((p) => {
          const hay = (p.name + ' ' + p.dept + ' ' + p.email).toLowerCase();
          return terms.every((t) => hay.includes(t));
        });
        shown = all.slice(0, MAX);
        list.innerHTML = '';
        shown.forEach((p, i) => {
          const o = document.createElement('div');
          o.id = list.id + '-o' + i;
          o.setAttribute('role', 'option');
          o.setAttribute('aria-selected', 'false');
          o.className = 'flex items-baseline gap-2 px-2.5 py-1.5 rounded-md cursor-pointer text-[13px] hover:bg-canvas';
          o.innerHTML = '<span class="text-ink truncate"></span><span class="text-[12px] text-muted truncate"></span><span class="ml-auto text-[12px] text-faint truncate"></span>';
          o.children[0].textContent = p.name;
          o.children[1].textContent = p.dept || '';
          o.children[2].textContent = p.email || '';
          // mousedown, not click: keep focus in the input so blur does not close first.
          o.addEventListener('mousedown', (e) => {
            e.preventDefault();
            pick(p);
          });
          list.appendChild(o);
        });
        if (!shown.length) {
          const none = document.createElement('div');
          none.className = 'px-2.5 py-2 text-[13px] text-muted';
          none.textContent = 'No one matches "' + input.value.trim() + '".';
          list.appendChild(none);
        } else if (all.length > MAX) {
          const more = document.createElement('div');
          more.className = 'px-2.5 py-1.5 text-[12px] text-faint';
          more.textContent = (all.length - MAX) + ' more — keep typing to narrow it down';
          list.appendChild(more);
        }
        list.hidden = false;
        input.setAttribute('aria-expanded', 'true');
        setActive(0);
      }

      function pick(p) {
        value.value = String(p.id);
        input.value = label(p);
        validity();
        close();
      }

      input.addEventListener('input', () => {
        value.value = '';
        validity();
        render();
      });
      input.addEventListener('focus', () => {
        if (!value.value) render();
      });
      input.addEventListener('blur', () => {
        // Typed an exact name? Take it rather than making them pick it again.
        if (!value.value && input.value.trim()) {
          const typed = input.value.trim().toLowerCase();
          const exact = people.filter((p) => p.name.toLowerCase() === typed || label(p).toLowerCase() === typed);
          if (exact.length === 1) pick(exact[0]);
        }
        close();
      });
      input.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
          e.preventDefault();
          if (list.hidden) render();
          else setActive(active + (e.key === 'ArrowDown' ? 1 : -1));
        } else if (e.key === 'Enter') {
          if (!list.hidden && shown[active]) {
            e.preventDefault(); // pick, don't submit the half-filled form
            pick(shown[active]);
          }
        } else if (e.key === 'Escape' && !list.hidden) {
          e.stopPropagation(); // close the list, not the whole dialog
          close();
        }
      });

      const url = box.dataset.peopleUrl;
      if (url) {
        const refresh = () => {
          if (!document.contains(box)) {
            window.removeEventListener('focus', refresh);
            return;
          }
          fetchFragment(url)
            .then((r) => (r.ok ? r.json() : null))
            .then((rows) => {
              if (Array.isArray(rows)) people = rows;
            })
            .catch(() => {});
        };
        window.addEventListener('focus', refresh);
      }
    });
  }

  /* ---------- portal live search ---------- */
  const portalSearch = $('#portalSearch');
  if (portalSearch) {
    const box = $('#portalResults');
    let seq = 0;
    portalSearch.addEventListener('input', () => {
      const q = portalSearch.value.trim();
      if (!q) {
        box.classList.add('hidden');
        return;
      }
      const mine = ++seq;
      fetchFragment(portalSearch.dataset.searchUrl + '?q=' + encodeURIComponent(q))
        .then((r) => r.text())
        .then((html) => {
          if (mine !== seq) return;
          box.innerHTML = html;
          box.classList.remove('hidden');
        });
    });
    document.addEventListener('click', (e) => {
      if (!box.contains(e.target) && e.target !== portalSearch) box.classList.add('hidden');
    });
  }

  /* ---------- ticket list: bulk selection ---------- */
  const bulkForm = $('#bulkForm');
  if (bulkForm) {
    const bar = $('#bulkBar');
    const count = $('#bulkCount');

    function refresh() {
      const checked = $$('input[data-check]').filter((c) => c.checked);
      $$('input[name="ids[]"]', bulkForm).forEach((n) => n.remove());
      checked.forEach((c) => {
        const h = document.createElement('input');
        h.type = 'hidden';
        h.name = 'ids[]';
        h.value = c.dataset.check;
        bulkForm.appendChild(h);
      });
      if (checked.length) {
        bar.classList.remove('hidden');
        bar.classList.add('flex');
        count.textContent = checked.length + ' selected';
      } else {
        bar.classList.add('hidden');
        bar.classList.remove('flex');
      }
      $$('[data-row]').forEach((row) => {
        const c = $('input[data-check]', row);
        row.classList.toggle('bg-brand-50', c && c.checked);
      });
    }

    document.addEventListener('change', (e) => {
      if (e.target.matches('input[data-check-all]')) {
        $$('input[data-check]').forEach((c) => (c.checked = e.target.checked));
        refresh();
      } else if (e.target.matches('input[data-check]')) {
        refresh();
      } else if (e.target.matches('select[data-bulk]')) {
        if (!e.target.value) return;
        $('#bulkAction').value = e.target.dataset.bulk;
        $('#bulkValue').value = e.target.value;
        bulkForm.submit();
      }
    });

    $$('[data-bulk-submit]').forEach((btn) =>
      btn.addEventListener('click', () => {
        const ids = $$('input[name="ids[]"]', bulkForm);
        if (btn.dataset.bulkSubmit === 'merge' && ids.length < 2) {
          toast('Select at least two tickets to merge', 'warn');
          return;
        }
        if (btn.dataset.bulkSubmit === 'delete' && !window.confirm('Delete ' + ids.length + ' selected ticket(s)?')) return;
        $('#bulkAction').value = btn.dataset.bulkSubmit;
        $('#bulkValue').value = '';
        bulkForm.submit();
      })
    );
    $$('[data-clear-selection]').forEach((btn) =>
      btn.addEventListener('click', () => {
        $$('input[data-check]').forEach((c) => (c.checked = false));
        const all = $('input[data-check-all]');
        if (all) all.checked = false;
        refresh();
      })
    );

    // Below md the filter controls sit behind a "Filters" button.
    const filtersBtn = $('[data-filters-toggle]');
    const filtersPanel = filtersBtn && document.getElementById(filtersBtn.getAttribute('aria-controls'));
    if (filtersPanel) {
      filtersBtn.addEventListener('click', () => {
        const open = filtersPanel.classList.contains('hidden');
        filtersPanel.classList.toggle('hidden', !open);
        filtersPanel.classList.toggle('flex', open);
        filtersBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
      });
    }

    // "More filters" popover (<details>): close on an outside click or Escape.
    const more = $('details[data-more-filters]');
    if (more) {
      document.addEventListener('click', (e) => {
        if (more.open && !more.contains(e.target)) more.open = false;
      });
      document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && more.open) {
          more.open = false;
          $('summary', more).focus();
        }
      });
    }

    // Row density: comfortable (two lines) or compact (one line), remembered per browser.
    const rowList = $('#ticketRows');
    const densityBtn = $('[data-density-toggle]');
    if (rowList && densityBtn) {
      const KEY = 'th.ticketDensity';
      const apply = (compact) => {
        rowList.dataset.density = compact ? 'compact' : 'comfortable';
        densityBtn.setAttribute('aria-pressed', compact ? 'true' : 'false');
      };
      let compact = false;
      try {
        compact = localStorage.getItem(KEY) === 'compact';
      } catch (e) {
        /* storage blocked: stay comfortable */
      }
      apply(compact);
      densityBtn.addEventListener('click', () => {
        compact = !compact;
        apply(compact);
        try {
          localStorage.setItem(KEY, compact ? 'compact' : 'comfortable');
        } catch (e) {
          /* not remembered, still applied */
        }
      });
    }
  }

  /* ---------- composer (ticket detail) ---------- */
  /* Small anchored menus: <details data-menu>. Opening and closing is native;
     this closes them on an outside click, on Escape, and after an item is chosen. */
  if ($('details[data-menu]')) {
    document.addEventListener('click', (e) => {
      $$('details[data-menu][open]').forEach((d) => {
        const inside = d.contains(e.target);
        if (!inside || (e.target.closest('button, a') && !e.target.closest('summary'))) d.open = false;
      });
    });
    document.addEventListener('keydown', (e) => {
      if (e.key !== 'Escape') return;
      $$('details[data-menu][open]').forEach((d) => {
        d.open = false;
        const s = $('summary', d);
        if (s) s.focus();
      });
    });
  }

  const composerForm = $('#composerForm');
  if (composerForm) {
    const kindInput = $('input[name=kind]', composerForm);
    const textarea = $('#composer');
    const sendBtn = $('#composerSend');
    const sendLabel = $('#composerSendLabel');
    const box = $('#composerBox');

    // Active tab is filled (reply: emphasis, note: amber with dark text);
    // inactive is a ghost button, and only it gets a hover fill.
    const TAB_ON = {
      reply: ['bg-emphasis', 'text-on-emphasis', 'border-emphasis'],
      note: ['bg-signal-400', 'text-on-signal', 'border-signal-400'],
    };
    const TAB_OFF = ['bg-white', 'text-ink-500', 'border-line', 'hover:bg-canvas'];
    const SEND = {
      reply: ['bg-brand', 'text-white', 'hover:bg-brand-600'],
      note: ['bg-signal-400', 'text-on-signal', 'hover:bg-signal'],
    };
    const allOf = (map) => Object.values(map).flat();

    $$('[data-composer-tab]').forEach((tab) =>
      tab.addEventListener('click', () => {
        const kind = tab.dataset.composerTab;
        kindInput.value = kind;
        if (box) box.dataset.mode = kind; // drives the note-mode tint and lock label in the markup
        $$('[data-composer-tab]').forEach((t) => {
          const on = t === tab;
          t.classList.remove(...allOf(TAB_ON), ...TAB_OFF);
          t.classList.add(...(on ? TAB_ON[t.dataset.composerTab] : TAB_OFF));
          t.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        textarea.placeholder = kind === 'reply' ? textarea.dataset.phReply : textarea.dataset.phNote;
        sendLabel.textContent = kind === 'reply' ? 'Send reply' : 'Save note';
        sendBtn.classList.remove(...allOf(SEND));
        sendBtn.classList.add(...SEND[kind]);
      })
    );

    // Details card: choices save as soon as they change. Typed text waits for
    // Enter or the Save button, since saving on blur reloads the page and would
    // swallow whatever the agent clicked next. Required fields are checked
    // first, since a plain submit would skip the browser's validation.
    const isTyped = (el) => el.matches('textarea, input:not([type]), input[type=text], input[type=email], input[type=url], input[type=number], input[type=tel], input[type=search]');
    $$('form[data-autosave]').forEach((form) => {
      const status = $('[data-autosave-status]', form.closest('section') || document);
      const saveBox = $('[data-autosave-save]', form);
      const say = (key, fallback, cls) => {
        if (!status) return;
        status.textContent = status.dataset[key] || fallback;
        status.className = 'text-[12px] ' + cls;
      };
      form.addEventListener('input', (e) => {
        if (!isTyped(e.target)) return;
        if (saveBox) saveBox.hidden = false;
        say('unsaved', 'Unsaved changes', 'text-signal-text font-medium');
      });
      form.addEventListener('change', (e) => {
        if (isTyped(e.target)) return;
        if (!form.reportValidity()) return;
        say('saving', 'Saving…', 'text-muted');
        form.submit();
      });
      form.addEventListener('submit', () => say('saving', 'Saving…', 'text-muted'));
    });

    document.addEventListener('change', (e) => {
      if (e.target.matches('select[data-canned]')) {
        const body = e.target.selectedOptions[0] ? e.target.selectedOptions[0].dataset.body : '';
        if (body) {
          textarea.value = body;
          textarea.focus();
        }
        e.target.value = '';
      }
    });

    document.addEventListener('keydown', (e) => {
      if ((e.metaKey || e.ctrlKey) && e.key === 'Enter' && document.activeElement === textarea) {
        e.preventDefault();
        composerForm.submit();
      }
    });
  }

  /* ---------- automation rule builder (admin) ---------- */
  function autoValueControl(type, value) {
    const A = window.THAUTO || {};
    const base = 'flex-1 min-w-0 h-9 px-2 rounded-lg border border-line bg-white text-[13px]';
    // Values come from admin-authored names, so build DOM nodes rather than
    // concatenating HTML — a group named "<img onerror=...>" must stay inert.
    const buildSelect = (pairs) => {
      const sel = document.createElement('select');
      sel.name = 'act_value[]';
      sel.className = base;
      sel.setAttribute('aria-label', 'Action value');
      pairs.forEach((p) => {
        const v = Array.isArray(p) ? p[0] : p;
        const l = Array.isArray(p) ? p[1] : p;
        const o = new Option(l, v, false, String(v) === String(value));
        sel.appendChild(o);
      });
      return sel.outerHTML;
    };

    switch (type) {
      case 'set_status': return buildSelect(A.statuses || []);
      case 'set_priority': return buildSelect(A.priorities || []);
      case 'move_group': return buildSelect(A.groups || []);
      case 'assign_agent': return buildSelect(A.agents || []);
      case 'email_template': return buildSelect(A.templates || []);
      case 'escalate': return '<input type="hidden" name="act_value[]" value=""><span class="text-[12px] text-faint self-center">no value needed</span>';
      case 'add_tag': return '<input name="act_value[]" aria-label="Action value" placeholder="tag-name" class="flex-1 min-w-0 h-9 px-2.5 rounded-lg border border-line text-[13px]">';
      case 'webhook': return '<input name="act_value[]" type="url" aria-label="Action value" placeholder="https://hooks.example.com/..." class="flex-1 min-w-0 h-9 px-2.5 rounded-lg border border-line text-[13px] font-mono">';
      default:
        return '<textarea name="act_value[]" rows="3" aria-label="Action value" placeholder="Message — placeholders like {{ticket.id}}, {{requester.first}}, {{ticket.url}} work here" class="flex-1 min-w-0 px-2.5 py-2 rounded-lg border border-line text-[13px] font-mono leading-relaxed"></textarea>';
    }
  }

  document.addEventListener('click', (e) => {
    const add = e.target.closest('[data-auto-add]');
    if (add) {
      const kind = add.dataset.autoAdd;
      const rows = add.closest('div').parentNode.querySelector('[data-auto-rows="' + kind + '"]');
      const tpl = $('#tpl-auto' + (kind === 'cond' ? 'Cond' : 'Act') + 'Row');
      if (rows && tpl) rows.appendChild(tpl.content.firstElementChild.cloneNode(true));
      return;
    }
    const rm = e.target.closest('[data-auto-remove]');
    if (rm) rm.closest('[data-auto-row]').remove();
  });

  document.addEventListener('change', (e) => {
    if (e.target.matches('select[data-act-type]')) {
      const slot = e.target.closest('[data-auto-row]').querySelector('[data-value-slot]');
      if (slot) slot.innerHTML = autoValueControl(e.target.value, '');
    }
  });

  /* ---------- ticket row action menu ---------- */
  /* Anchored under the kebab as a role="menu" popover (was a centred modal). */
  function openRowMenu(trigger) {
    let cfg;
    try { cfg = JSON.parse(trigger.dataset.rowMenu); } catch (e) { return; }
    const base = TH.appBase + '/tickets/' + encodeURIComponent(cfg.code);
    const item = 'w-full flex items-center gap-2.5 h-9 px-2.5 rounded-lg hover:bg-canvas focus-visible:bg-canvas text-[13px] text-left ';
    const postForm = (action, label, icon, tone, confirmMsg) =>
      '<form method="post" action="' + base + '/' + action + '" class="m-0" role="none"' +
      (confirmMsg ? ' data-confirm="' + confirmMsg + '" data-confirm-label="Delete" data-confirm-title="Delete this ticket?"' : '') + '>' +
      '<input type="hidden" name="' + TH.csrfName + '" value="' + TH.csrfValue + '">' +
      '<button type="submit" role="menuitem" class="' + item + (tone || 'text-ink-500') + '">' + icon + label + '</button></form>';

    const IC = {
      ext: '<svg class="w-4 h-4 text-faint" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M21 14v5a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5"/></svg>',
      user: '<svg class="w-4 h-4 text-faint" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>',
      check: '<svg class="w-4 h-4 text-faint" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>',
      warn: '<svg class="w-4 h-4 text-faint" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M10.3 3.7 1.9 18a2 2 0 0 0 1.7 3h16.8a2 2 0 0 0 1.7-3L13.7 3.7a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/></svg>',
      trash: '<svg class="w-4 h-4 text-faint" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14"/></svg>'
    };

    const wrap = document.createElement('div');
    wrap.className = 'p-1.5';
    wrap.innerHTML =
      '<div class="px-2.5 pt-1 pb-1.5 min-w-0" aria-hidden="true"><div class="font-mono text-[11px] text-faint" data-code></div>' +
      '<div class="text-[12px] text-muted truncate" data-subject></div></div>' +
      '<a role="menuitem" href="' + base + '" class="' + item + 'text-ink-500">' + IC.ext + 'Open ticket</a>' +
      postForm('claim', 'Assign to me', IC.user) +
      (cfg.open ? postForm('resolve', 'Mark resolved', IC.check) : postForm('reopen', 'Reopen', IC.check)) +
      postForm('escalate', 'Escalate', IC.warn) +
      '<div class="my-1 border-t border-line" role="separator"></div>' +
      postForm('delete', 'Delete', IC.trash, 'text-alert', 'The ticket and its conversation will be removed. Requesters are not notified.');
    // Code and subject are text, never markup.
    $('[data-code]', wrap).textContent = cfg.code;
    $('[data-subject]', wrap).textContent = cfg.subject || '';

    openPopover(trigger, wrap, {
      place: 'below-end',
      width: '232px',
      role: 'menu',
      label: 'Actions for ' + cfg.code,
    });
  }

  /* ---------- global click handling ---------- */
  document.addEventListener('click', (e) => {
    const hit = (s) => e.target.closest(s);
    let el;

    if ((el = hit('[data-close-modal]'))) {
      closeModal();
      return;
    }
    if ((el = hit('[data-submit-modal]'))) {
      const form = $('form[data-primary]', modalRoot) || $('form', modalRoot);
      if (form) form.requestSubmit ? form.requestSubmit() : form.submit();
      return;
    }
    if ((el = hit('[data-row-menu]'))) {
      openRowMenu(el);
      return;
    }
    if ((el = hit('[data-popover]'))) {
      openTemplatePopover(el);
      return;
    }
    if ((el = hit('[data-fetch-popover]'))) {
      openFetchPopover(el);
      return;
    }
    if ((el = hit('[data-modal]'))) {
      openTemplateModal(el.dataset.modal);
      return;
    }
    if ((el = hit('[data-fetch-modal]'))) {
      openFetchModal(el.dataset.fetchModal);
      return;
    }
    if ((el = hit('[data-copy]'))) {
      e.preventDefault();
      copyText(el.dataset.copy)
        .then(() => toast('Copied'))
        .catch(() => toast('Could not copy — ' + el.dataset.copy, 'warn'));
      return;
    }
    if ((el = hit('[data-action="openNav"]'))) {
      $('#sidebar').classList.remove('-translate-x-full');
      $('#navScrim').classList.remove('hidden');
      return;
    }
    if ((el = hit('[data-action="closeNav"]')) || (e.target.id === 'navScrim')) {
      const sb = $('#sidebar');
      if (sb) sb.classList.add('-translate-x-full');
      const scrim = $('#navScrim');
      if (scrim) scrim.classList.add('hidden');
      return;
    }
  });

  /* Confirm-guarded forms */
  document.addEventListener(
    'submit',
    (e) => {
      const form = e.target;
      if (form.dataset.confirm && !form.dataset.confirmed) {
        e.preventDefault();
        openConfirmModal(form);
      }
    },
    true
  );

  /* Auto-submit selects/checkboxes: <select data-autosubmit> submits closest form */
  document.addEventListener('change', (e) => {
    if (e.target.matches('[data-autosubmit]')) {
      const f = e.target.closest('form');
      if (f) f.submit();
    }
    /* Attach buttons: <input type="file" data-file-count> shows "2 file(s)" in the <span> beside it */
    if (e.target.matches('input[type=file][data-file-count]')) {
      const out = e.target.parentNode.querySelector('span');
      if (out) out.textContent = e.target.files.length ? e.target.files.length + ' file(s)' : '';
    }
  });

  /* Keyboard: Ctrl/Cmd-K palette, Escape closes modal */
  document.addEventListener('keydown', (e) => {
    if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
      if ($('#tpl-palette')) {
        e.preventDefault();
        openTemplateModal('palette');
      }
    }
    if (e.key === 'Escape') {
      // Innermost first: an open popover closes (focus back to its trigger)
      // before the modal underneath it, if any.
      if (pop) {
        closePopover(true);
        return;
      }
      closeModal();
    }
  });

  /* Deep link to a dialog on another page, e.g. the new-ticket modal's
     "+ Add person" → /app/admin/people#open=addPerson. Template dialogs only. */
  const openHash = /^#open=([\w-]+)$/.exec(window.location.hash);
  if (openHash && $('#tpl-' + openHash[1])) openTemplateModal(openHash[1]);
})();
