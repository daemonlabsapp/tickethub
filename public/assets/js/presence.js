/* TicketHub: "someone else is on this ticket" banner for the agent ticket page.
   Polls GET <ticket>/presence every ~20 s while the tab is visible, reporting
   whether this agent is typing a public reply, and shows the other agents the
   server lists (first names) in #presence, an aria-live="polite" region.
   GET on purpose: CSRF tokens rotate on every POST, so a background POST
   would invalidate the token in every form on the page.
   Loaded only by app/Views/agent/ticket.php; depends on nothing else. */
(function () {
  'use strict';

  const root = document.getElementById('presence');
  if (!root || !root.dataset.url || !window.fetch) return;

  const box = root.querySelector('[data-presence-box]');
  const text = root.querySelector('[data-presence-text]');
  const iconViewing = root.querySelector('[data-presence-icon="viewing"]');
  const iconTyping = root.querySelector('[data-presence-icon="typing"]');
  const composer = document.getElementById('composer');
  const form = document.getElementById('composerForm');
  const kindInput = form ? form.querySelector('input[name="kind"]') : null;

  const INTERVAL = 20000;          // server keeps an entry for 60 s, so two misses are tolerated
  const TYPING_WINDOW = 25000;     // a keystroke counts as "replying" for about one poll
  const IDLE_LIMIT = 10 * 60000;   // no input for 10 min: stop reporting (and stop keeping the session warm)
  const MIN_GAP = 4000;            // never poll more often than this

  let lastKey = 0;
  let lastActivity = Date.now();
  let lastSent = 0;
  let reportedTyping = false;
  let inflight = false;
  let stopped = false;
  let shown = null;                // text currently displayed, so unchanged polls are not re-announced

  const isTyping = () => !!(composer && kindInput && kindInput.value === 'reply'
    && composer.value.trim() !== '' && Date.now() - lastKey < TYPING_WINDOW);

  function joinNames(names) {
    try {
      return new Intl.ListFormat(document.documentElement.lang || undefined, { style: 'long', type: 'conjunction' }).format(names);
    } catch (e) {
      return names.join(', ');
    }
  }
  const sentence = (key, names) => (root.dataset[key] || '').replace('{names}', joinNames(names));

  function render(others) {
    const typers = others.filter((o) => o && o.typing).map((o) => String(o.name));
    const viewers = others.filter((o) => o && !o.typing).map((o) => String(o.name));
    const parts = [];
    if (typers.length) parts.push(sentence(typers.length === 1 ? 'typingOne' : 'typingMany', typers));
    if (viewers.length) parts.push(sentence(viewers.length === 1 ? 'viewingOne' : 'viewingMany', viewers));
    const msg = parts.join(' · ');
    if (msg === shown) return;
    shown = msg;

    const typing = typers.length > 0;
    text.textContent = msg;
    box.hidden = msg === '';
    iconTyping.hidden = !typing;
    iconViewing.hidden = typing;
    box.classList.toggle('border-info-100', !typing);
    box.classList.toggle('bg-info-50', !typing);
    box.classList.toggle('border-signal-100', typing);
    box.classList.toggle('bg-signal-50', typing);
  }

  function poll(force) {
    if (stopped || inflight || document.visibilityState !== 'visible') return;
    if (!force && Date.now() - lastSent < MIN_GAP) return;
    if (Date.now() - lastActivity > IDLE_LIMIT) {
      render([]);
      return;
    }
    inflight = true;
    lastSent = Date.now();
    reportedTyping = isTyping();
    fetch(root.dataset.url + '?typing=' + (reportedTyping ? '1' : '0'), {
      credentials: 'same-origin',
      cache: 'no-store',
      redirect: 'manual', // signed out: the filter redirects to /login; do not fetch that page
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    })
      .then((r) => {
        if (r.type === 'opaqueredirect' || r.status === 401 || r.status === 403 || r.status === 404) {
          stopped = true; // signed out or no longer allowed to see this ticket
          throw new Error('stop');
        }
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      })
      .then((j) => render(Array.isArray(j && j.others) ? j.others : []))
      .catch(() => { if (stopped) render([]); }) // transient failures: keep the last banner, try again next tick
      .finally(() => { inflight = false; });
  }

  // Activity keeps this agent "present"; coming back from idle reports at once.
  const wake = () => {
    const wasIdle = Date.now() - lastActivity > IDLE_LIMIT;
    lastActivity = Date.now();
    if (wasIdle) poll(true);
  };
  ['pointerdown', 'keydown', 'scroll', 'focusin'].forEach((ev) => document.addEventListener(ev, wake, { passive: true, capture: true }));

  // Starting (or stopping) a reply is reported promptly rather than at the next tick.
  if (composer) {
    composer.addEventListener('input', () => {
      lastKey = Date.now();
      wake();
      if (isTyping() !== reportedTyping) poll(false);
    });
  }

  // Leaving the page: no poll may race the form post and its redirect.
  if (form) form.addEventListener('submit', () => { stopped = true; });
  window.addEventListener('pagehide', () => { stopped = true; });
  window.addEventListener('pageshow', (e) => {
    if (e.persisted) { stopped = false; poll(true); } // restored from the back/forward cache
  });

  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') poll(true);
  });
  setInterval(() => poll(true), INTERVAL);
  poll(true);
})();
