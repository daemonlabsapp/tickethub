<?php /* Toast stack (app.js toast()). The two live regions exist from page load so
         screen readers announce what is added later: status messages politely,
         errors (which stay until dismissed) at once. */ ?>
<div id="toastRoot" class="fixed <?= esc($bottom ?? 'bottom-5', 'attr') ?> left-1/2 -translate-x-1/2 z-90 flex flex-col items-center gap-2 max-w-[calc(100vw-24px)]">
  <div data-toast-polite aria-live="polite" class="flex flex-col items-center gap-2"></div>
  <div data-toast-alert role="alert" class="flex flex-col items-center gap-2"></div>
</div>
