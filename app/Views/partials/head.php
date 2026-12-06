<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<meta name="csrf-name" content="<?= csrf_token() ?>">
<meta name="csrf-value" content="<?= csrf_hash() ?>">
<title><?= esc($title ?? \App\Libraries\Branding::name()) ?></title>
<script<?= \App\Libraries\Csp::attr() ?>>
/* Pre-paint: apply the saved theme before the stylesheet or fonts load so there is no flash. */
(function(){try{var t=localStorage.getItem('th-theme');if(t==='dark'||t==='light'){document.documentElement.setAttribute('data-theme',t);}}catch(e){}})();
</script>
<?php // Fonts are self-hosted (public/assets/fonts, declared in resources/css/fonts.css): no third-party requests. Preload the body text face. ?>
<link rel="preload" href="<?= base_url('assets/fonts/ibm-plex-sans-latin-400-normal.woff2') ?>" as="font" type="font/woff2" crossorigin>
<?php /* Built from resources/css/app.css with `npm run build:css`; the mtime busts caches after a rebuild. */ $thCss = FCPATH . 'assets/css/tailwind.css'; ?>
<link rel="stylesheet" href="<?= base_url('assets/css/tailwind.css') ?>?v=<?= is_file($thCss) ? filemtime($thCss) : 0 ?>">
<?php /* Admin → Branding: favicon and the brand-colour variables, after the stylesheet so they win. */ ?>
<?= \App\Libraries\Branding::headTags() ?>
