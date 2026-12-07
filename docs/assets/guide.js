/* TicketHub guide: phone menu, section search, current-section highlight and
   copy buttons. Everything works without it; this only adds comfort. */
(function () {
  'use strict';

  document.documentElement.classList.add('js');

  var side = document.getElementById('sidebar');
  var btn = document.querySelector('.menu-btn');

  // ---------------------------------------------------------------- phone menu
  function setOpen(open) {
    document.body.classList.toggle('nav-open', open);
    if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open && side) {
      var input = side.querySelector('input[type="search"]');
      if (input) input.focus();
    }
  }
  if (btn) {
    btn.addEventListener('click', function () {
      setOpen(!document.body.classList.contains('nav-open'));
    });
  }
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && document.body.classList.contains('nav-open')) {
      setOpen(false);
      if (btn) btn.focus();
    }
  });
  document.addEventListener('click', function (e) {
    if (!document.body.classList.contains('nav-open')) return;
    if (side && side.contains(e.target)) {
      if (e.target.closest('a')) setOpen(false);
      return;
    }
    if (btn && btn.contains(e.target)) return;
    setOpen(false);
  });

  // ---------------------------------------------------------------- search
  // Filters the sidebar, which lists every section of every page.
  if (side) {
    var input = side.querySelector('input[type="search"]');
    var groups = Array.prototype.slice.call(side.querySelectorAll('details'));
    var openState = groups.map(function (d) { return d.open; });

    var norm = function (s) {
      return s.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
    };

    var filter = function () {
      var q = norm(input.value.trim());
      var words = q ? q.split(/\s+/) : [];
      var any = false;
      side.classList.toggle('searching', words.length > 0);

      groups.forEach(function (d, i) {
        var pageText = norm(d.querySelector('summary').textContent);
        var items = Array.prototype.slice.call(d.querySelectorAll('li'));
        var groupHit = false;
        items.forEach(function (li) {
          var text = norm(li.textContent + ' ' + (li.getAttribute('data-k') || '') + ' ' + pageText);
          var hit = words.every(function (w) { return text.indexOf(w) !== -1; });
          li.hidden = words.length > 0 && !hit;
          if (hit) groupHit = true;
        });
        if (words.length) {
          d.hidden = !groupHit;
          d.open = groupHit;
          if (groupHit) any = true;
        } else {
          d.hidden = false;
          d.open = openState[i];
        }
      });
      side.classList.toggle('empty', words.length > 0 && !any);
    };

    if (input) {
      input.addEventListener('input', filter);
      input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
          var first = side.querySelector('details:not([hidden]) li:not([hidden]) a');
          if (first) { e.preventDefault(); window.location.href = first.href; }
        } else if (e.key === 'Escape' && input.value) {
          e.stopPropagation();
          input.value = '';
          filter();
        }
      });
    }
  }

  // ---------------------------------------------------------------- current section
  if (side && 'IntersectionObserver' in window) {
    var links = {};
    Array.prototype.forEach.call(side.querySelectorAll('details[open] li:not(.lvl3) a'), function (a) {
      var hash = a.getAttribute('href').split('#')[1];
      if (hash) links[hash] = a;
    });
    var heads = Array.prototype.slice.call(document.querySelectorAll('main h2[id]'));
    var current = null;
    var mark = function (id) {
      if (current === id || !links[id]) return;
      if (current && links[current]) links[current].removeAttribute('aria-current');
      links[id].setAttribute('aria-current', 'true');
      current = id;
    };
    var io = new IntersectionObserver(function () {
      var best = null;
      heads.forEach(function (h) {
        if (h.getBoundingClientRect().top < window.innerHeight * 0.35) best = h;
      });
      if (best) mark(best.id);
    }, { rootMargin: '0px 0px -60% 0px', threshold: [0, 1] });
    heads.forEach(function (h) { io.observe(h); });
  }

  // ---------------------------------------------------------------- copy buttons
  if (navigator.clipboard) {
    Array.prototype.forEach.call(document.querySelectorAll('main pre'), function (pre) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'copy';
      b.textContent = 'Copy';
      b.addEventListener('click', function () {
        var code = pre.querySelector('code') || pre;
        navigator.clipboard.writeText(code.textContent).then(function () {
          b.textContent = 'Copied';
          setTimeout(function () { b.textContent = 'Copy'; }, 1500);
        });
      });
      pre.appendChild(b);
    });
  }
})();
