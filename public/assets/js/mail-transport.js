/* Admin → Email settings: show the SMTP server fields or the Microsoft 365
   (Graph) notes to match the "Send through" choice. The page is rendered in the
   saved state, so without JavaScript it is still correct after saving.
   Markup: <input type="radio" name="mail_transport" value="smtp|graph">,
           [data-mail-smtp] and [data-mail-graph] blocks. */
(function () {
  'use strict';
  var radios = document.querySelectorAll('input[name="mail_transport"]');
  if (!radios.length) return;

  function sync() {
    var graph = !!document.querySelector('input[name="mail_transport"][value="graph"]:checked');
    document.querySelectorAll('[data-mail-smtp]').forEach(function (el) { el.hidden = graph; });
    document.querySelectorAll('[data-mail-graph]').forEach(function (el) { el.hidden = !graph; });
  }

  radios.forEach(function (r) { r.addEventListener('change', sync); });
  sync();
})();
