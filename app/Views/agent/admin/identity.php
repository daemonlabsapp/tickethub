<?php
/** Admin → Identity & 2FA tab body. Vars: $settings, $groups, $me, $inputCls, $mfaUsers, $ldapAvailable, $oidcCallback, $samlAvailable, $samlAcsUrl, $samlMetadataUrl, $samlEntityId. */
helper('i18n'); // th_ui() translates stored role values
$s = static fn (string $k, string $d = '') => esc($settings[$k] ?? $d, 'attr');
$mfaPolicy = $settings['mfa_required_roles'] ?? 'none';
$oidcOn = ($settings['oidc_enabled'] ?? '0') === '1';
$ldapOn = ($settings['ldap_enabled'] ?? '0') === '1';
$samlOn = ($settings['saml_enabled'] ?? '0') === '1';
$lbl = 'block text-[12px] font-medium text-ink-500 mb-1.5';
$hint = 'text-[12px] text-faint mt-1';
$check = 'w-[15px] h-[15px] rounded-sm border-line';
$footer = 'flex items-center gap-2 px-4 py-3.5 border-t border-line bg-canvas rounded-b-xl';
$ssoPolicy = $settings['sso_required_roles'] ?? 'none';
$anySsoOn = ($settings['azure_enabled'] ?? '0') === '1' || $oidcOn || $ldapOn || $samlOn;
?>
<div class="space-y-4">

  <!-- ============ SSO enforcement ============ -->
  <form method="post" action="<?= site_url('app/admin/identity/sso-required') ?>">
    <?= csrf_field() ?>
    <section class="bg-white border border-line rounded-xl shadow-card">
      <?= th_card_head(esc(lang('Admin.identity.sso.title')), '<span class="' . ($ssoPolicy !== 'none' ? 'text-brand' : 'text-faint') . ' font-semibold">' . ($ssoPolicy === 'all' ? lang('Admin.identity.state.requiredAll') : ($ssoPolicy === 'agents' ? lang('Admin.identity.state.requiredAgents') : lang('Admin.identity.state.optional')))  . '</span>') ?>
      <div class="p-4 grid sm:grid-cols-2 gap-3.5">
        <div>
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.sso.who') ?></span>
          <select name="sso_required_roles" class="<?= $inputCls ?>">
            <?php foreach (['none' => lang('Admin.identity.sso.opt.none'), 'agents' => lang('Admin.identity.sso.opt.agents'), 'all' => lang('Admin.identity.sso.opt.all')] as $v => $l): ?>
            <option value="<?= $v ?>" <?= $ssoPolicy === $v ? 'selected' : '' ?>><?= $l ?></option>
            <?php endforeach ?>
          </select></label>
          <?php if ($ssoPolicy !== 'none' && ! $anySsoOn): ?>
          <p class="text-[12px] text-alert mt-1 flex items-start gap-1.5"><?= th_icon('warn', 'w-3.5 h-3.5 mt-0.5') ?> <?= lang('Admin.identity.sso.noneEnabled') ?></p>
          <?php else: ?>
          <p class="<?= $hint ?>"><?= lang('Admin.identity.sso.hint') ?></p>
          <?php endif ?>
        </div>
        <div class="rounded-lg border border-line bg-canvas p-3 text-[13px] text-ink-500 leading-relaxed">
          <?= lang('Admin.identity.sso.adminsExempt') ?>
        </div>
      </div>
      <div class="<?= $footer ?>">
        <?= th_btn(esc(lang('Admin.identity.savePolicy')), 'type="submit"', 'brand', '', 'md') ?>
      </div>
    </section>
  </form>

  <!-- ============ Two-factor policy ============ -->
  <form method="post" action="<?= site_url('app/admin/identity/mfa') ?>">
    <?= csrf_field() ?>
    <section class="bg-white border border-line rounded-xl shadow-card">
      <?= th_card_head(esc(lang('Admin.identity.mfa.title')), '<span class="' . ($mfaPolicy !== 'none' ? 'text-brand' : 'text-faint') . ' font-semibold">' . ($mfaPolicy === 'all' ? lang('Admin.identity.state.requiredAll') : ($mfaPolicy === 'agents' ? lang('Admin.identity.state.requiredAgents') : lang('Admin.identity.state.optional')))  . '</span>') ?>
      <div class="p-4 grid sm:grid-cols-2 gap-3.5">
        <div>
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.mfa.who') ?></span>
          <select name="mfa_required_roles" class="<?= $inputCls ?>">
            <?php foreach (['none' => lang('Admin.identity.mfa.opt.none'), 'agents' => lang('Admin.identity.mfa.opt.agents'), 'all' => lang('Admin.identity.sso.opt.all')] as $v => $l): ?>
            <option value="<?= $v ?>" <?= $mfaPolicy === $v ? 'selected' : '' ?>><?= $l ?></option>
            <?php endforeach ?>
          </select></label>
          <p class="<?= $hint ?>"><?= lang('Admin.identity.mfa.hint', ['<code class="font-mono">' . site_url('account/security') . '</code>']) ?></p>
        </div>
        <div class="rounded-lg border border-line bg-canvas p-3 text-[13px] text-ink-500 leading-relaxed">
          <?= lang('Admin.identity.mfa.codes', [\App\Libraries\Settings::encryptionAvailable() ? lang('Admin.identity.mfa.encrypted') : '<b>' . lang('Admin.identity.mfa.plaintext') . '</b>']) ?>
        </div>
      </div>
      <div class="<?= $footer ?>">
        <span class="text-[12px] text-muted"><?= esc(lang('Admin.identity.mfa.enrolledCount', [count($mfaUsers)])) ?></span>
        <div class="flex-1"></div>
        <?= th_btn(esc(lang('Admin.identity.savePolicy')), 'type="submit"', 'brand', '', 'md') ?>
      </div>
    </section>
  </form>

  <?php if ($mfaUsers): ?>
  <section class="bg-white border border-line rounded-xl shadow-card">
    <?= th_card_head(esc(lang('Admin.identity.enrolled.title')), '<span class="text-muted">' . lang('Admin.identity.enrolled.sub') . '</span>') ?>
    <div role="table" aria-label="<?= esc(lang('Admin.identity.enrolled.title'), 'attr') ?>">
    <?= th_table_head([[lang('Admin.identity.enrolled.person'), 'flex-1'], [lang('Admin.identity.enrolled.role'), 'w-[120px]'], [lang('Admin.identity.enrolled.when'), 'w-[150px]'], ['', 'w-[110px] text-right']]) ?>
    <div role="rowgroup">
    <?php foreach ($mfaUsers as $u): ?>
    <div role="row" class="flex items-center gap-3 px-4 py-2.5 border-b border-line last:border-0 text-[13px]">
      <div role="cell" class="flex-1 min-w-0"><div class="text-ink truncate"><?= esc($u['name']) ?></div><div class="text-[12px] text-faint truncate"><?= esc($u['email']) ?></div></div>
      <div role="cell" class="w-[120px] text-muted"><?= esc(th_ui('Common.role.' . $u['role'], $u['role'])) ?></div>
      <div role="cell" class="w-[150px] text-muted"><?= esc(th_date($u['totp_enabled_at'])) ?></div>
      <div role="cell" class="w-[110px] text-right">
        <form method="post" action="<?= site_url('app/admin/identity/users/' . (int) $u['id'] . '/reset-2fa') ?>" class="inline" data-confirm="<?= esc(lang('Admin.identity.reset.confirm', [$u['name']]), 'attr') ?>" data-confirm-title="<?= esc(lang('Admin.identity.reset.title'), 'attr') ?>" data-confirm-label="<?= esc(lang('Admin.identity.reset.label'), 'attr') ?>">
          <?= csrf_field() ?><?= th_btn(esc(lang('Admin.identity.reset.label')), 'type="submit"', 'danger', 'refresh') ?>
        </form>
      </div>
    </div>
    <?php endforeach ?>
    </div>
    </div>
  </section>
  <?php endif ?>

  <!-- ============ OpenID Connect ============ -->
  <form method="post" action="<?= site_url('app/admin/identity/oidc') ?>" id="oidcForm">
    <?= csrf_field() ?>
    <section class="bg-white border border-line rounded-xl shadow-card">
      <?= th_card_head(esc(lang('Admin.identity.oidc.title')), '<span class="' . ($oidcOn ? 'text-brand' : 'text-faint') . ' font-semibold">' . ($oidcOn ? lang('Admin.identity.state.enabled') : lang('Admin.identity.state.disabled')) . '</span>') ?>
      <div class="p-4 grid sm:grid-cols-2 gap-3.5">
        <label class="sm:col-span-2 flex items-center gap-2.5 rounded-lg border border-line bg-canvas p-3 cursor-pointer">
          <input type="checkbox" name="oidc_enabled" value="1" <?= $oidcOn ? 'checked' : '' ?> class="<?= $check ?>">
          <span class="text-[13px] font-medium text-ink"><?= lang('Admin.identity.oidc.show') ?></span>
          <span class="text-[12px] text-muted"><?= lang('Admin.identity.oidc.showSub') ?></span>
        </label>

        <div class="sm:col-span-2 flex flex-wrap items-center gap-2">
          <span class="text-[11px] font-semibold uppercase tracking-[.09em] text-faint"><?= lang('Admin.identity.oidc.presets') ?></span>
          <?= th_btn('Google Workspace', 'type="button" data-preset="google"') ?>
          <?= th_btn('Okta', 'type="button" data-preset="okta"') ?>
          <?= th_btn('Keycloak', 'type="button" data-preset="keycloak"') ?>
        </div>

        <div class="sm:col-span-2">
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.oidc.issuer') ?></span>
          <input name="oidc_issuer" id="oidc_issuer" value="<?= $s('oidc_issuer') ?>" placeholder="https://accounts.google.com" class="<?= $inputCls ?> font-mono text-[12px]"></label>
          <p class="<?= $hint ?>"><?= lang('Admin.identity.oidc.issuerHint', ['<code class="font-mono">&lt;issuer&gt;/.well-known/openid-configuration</code>']) ?></p>
        </div>
        <label class="block">
          <span class="<?= $lbl ?>"><?= lang('Admin.identity.oidc.clientId') ?></span>
          <input name="oidc_client_id" value="<?= $s('oidc_client_id') ?>" class="<?= $inputCls ?> font-mono text-[12px]">
        </label>
        <label class="block">
          <span class="<?= $lbl ?>"><?= lang('Admin.identity.oidc.clientSecret') ?></span>
          <input name="oidc_client_secret" type="password" value="" autocomplete="new-password" placeholder="<?= esc(($settings['oidc_client_secret'] ?? '') !== '' ? lang('Admin.identity.secretSaved') : lang('Admin.identity.oidc.secretPlaceholder'), 'attr') ?>" class="<?= $inputCls ?>">
        </label>
        <div>
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.oidc.scopes') ?></span>
          <input name="oidc_scopes" id="oidc_scopes" value="<?= $s('oidc_scopes', 'openid profile email') ?>" class="<?= $inputCls ?> font-mono text-[12px]"></label>
          <p class="<?= $hint ?>"><?= lang('Admin.identity.oidc.scopesHint', ['<code class="font-mono">groups</code>']) ?></p>
        </div>
        <label class="block">
          <span class="<?= $lbl ?>"><?= lang('Admin.identity.buttonLabel') ?></span>
          <input name="oidc_button_label" id="oidc_button_label" value="<?= $s('oidc_button_label') ?>" placeholder="<?= esc(lang('Admin.identity.signInWith', ['Google']), 'attr') ?>" maxlength="40" class="<?= $inputCls ?>">
        </label>

        <div class="sm:col-span-2 text-[11px] font-semibold uppercase tracking-[.09em] text-faint mt-1"><?= lang('Admin.identity.oidc.roleMapping') ?></div>
        <div class="grid grid-cols-[1fr_1fr] gap-2">
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.oidc.agentClaim') ?></span><input name="oidc_agent_claim" value="<?= $s('oidc_agent_claim') ?>" placeholder="groups" class="<?= $inputCls ?> font-mono text-[12px]"></label>
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.containsValue') ?><span class="sr-only"> <?= lang('Admin.identity.oidc.srAgent') ?></span></span><input name="oidc_agent_value" value="<?= $s('oidc_agent_value') ?>" placeholder="servicedesk" class="<?= $inputCls ?> font-mono text-[12px]"></label>
        </div>
        <div class="grid grid-cols-[1fr_1fr] gap-2">
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.oidc.adminClaim') ?></span><input name="oidc_admin_claim" value="<?= $s('oidc_admin_claim') ?>" placeholder="groups" class="<?= $inputCls ?> font-mono text-[12px]"></label>
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.containsValue') ?><span class="sr-only"> <?= lang('Admin.identity.oidc.srAdmin') ?></span></span><input name="oidc_admin_value" value="<?= $s('oidc_admin_value') ?>" placeholder="it-admins" class="<?= $inputCls ?> font-mono text-[12px]"></label>
        </div>
        <p class="sm:col-span-2 <?= $hint ?> mt-0!"><?= lang('Admin.identity.oidc.claimHint', ['<code class="font-mono">groups</code>', '<code class="font-mono">hd</code>', '<code class="font-mono">example.com</code>']) ?></p>

        <div class="sm:col-span-2">
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.oidc.domains') ?></span>
          <input name="oidc_allowed_domains" value="<?= $s('oidc_allowed_domains') ?>" placeholder="example.com" class="<?= $inputCls ?> font-mono text-[12px]">
          <?php $publicIssuer = str_contains(strtolower($settings['oidc_issuer'] ?? ''), 'accounts.google.com'); ?></label>
          <?php if ($publicIssuer && trim($settings['oidc_allowed_domains'] ?? '') === ''): ?>
          <p class="text-[12px] text-alert mt-1"><?= lang('Admin.identity.oidc.googleWarn') ?></p>
          <?php else: ?>
          <p class="<?= $hint ?>"><?= lang('Admin.identity.oidc.domainsHint', ['<code class="font-mono">email_verified</code>', '<code class="font-mono">sub</code>']) ?></p>
          <?php endif ?>
        </div>
        <label class="sm:col-span-2 flex items-center gap-2.5 rounded-lg border border-line bg-canvas p-3 cursor-pointer">
          <input type="checkbox" name="oidc_autoprovision" value="1" <?= ($settings['oidc_autoprovision'] ?? '1') === '1' ? 'checked' : '' ?> class="<?= $check ?>">
          <span class="text-[13px] font-medium text-ink"><?= lang('Admin.identity.autoprovision') ?></span>
          <span class="text-[12px] text-muted"><?= lang('Admin.identity.oidc.autoSub') ?></span>
        </label>

        <div class="sm:col-span-2 rounded-lg border border-line bg-canvas p-3">
          <div class="text-[11px] font-semibold uppercase tracking-[.09em] text-faint mb-1.5"><?= lang('Admin.identity.setup') ?></div>
          <ol class="text-[13px] text-ink-500 leading-relaxed list-decimal ml-4 space-y-1">
            <li><?= lang('Admin.identity.oidc.step1', ['<b>Web</b>']) ?></li>
            <li><?= lang('Admin.identity.oidc.step2', ['<code class="font-mono text-[12px] bg-white border border-line rounded-sm px-1.5 py-0.5 select-all">' . esc($oidcCallback) . '</code>']) ?></li>
            <li><?= lang('Admin.identity.oidc.step3') ?></li>
          </ol>
        </div>
      </div>
      <div class="<?= $footer ?>">
        <span class="text-[12px] text-muted"><?= lang('Admin.identity.oidc.footer') ?></span>
        <div class="flex-1"></div>
        <?= th_btn(esc(lang('Admin.identity.oidc.test')), 'type="submit" form="oidcTest"', 'ghost', '', 'md') ?>
        <?= th_btn(esc(lang('Admin.identity.saveSettings')), 'type="submit"', 'brand', '', 'md') ?>
      </div>
    </section>
  </form>
  <form method="post" action="<?= site_url('app/admin/identity/oidc/test') ?>" id="oidcTest" class="hidden"><?= csrf_field() ?></form>

  <!-- ============ SAML 2.0 ============ -->
  <form method="post" action="<?= site_url('app/admin/identity/saml') ?>">
    <?= csrf_field() ?>
    <section class="bg-white border border-line rounded-xl shadow-card">
      <?= th_card_head(esc(lang('Admin.identity.saml.title')), '<span class="' . ($samlOn && $samlAvailable ? 'text-brand' : 'text-faint') . ' font-semibold">' . ($samlAvailable ? ($samlOn ? lang('Admin.identity.state.enabled') : lang('Admin.identity.state.disabled')) : lang('Admin.identity.state.unavailable')) . '</span>') ?>
      <?php if (! $samlAvailable): ?>
      <div class="mx-4 mt-4 rounded-lg border border-alert/40 bg-alert/5 px-3.5 py-3 text-[13px] text-ink flex items-start gap-2.5">
        <span class="text-alert mt-0.5"><?= th_icon('warn', 'w-4 h-4') ?></span>
        <div><b><?= lang('Admin.identity.saml.missing') ?></b> <span class="text-muted"><?= lang('Admin.identity.saml.missingSub', ['<code class="font-mono">composer install</code>']) ?></span></div>
      </div>
      <?php endif ?>
      <fieldset <?= $samlAvailable ? '' : 'disabled' ?> class="<?= $samlAvailable ? '' : 'opacity-60' ?>">
      <div class="p-4 grid sm:grid-cols-2 gap-3.5">
        <label class="sm:col-span-2 flex items-center gap-2.5 rounded-lg border border-line bg-canvas p-3 cursor-pointer">
          <input type="checkbox" name="saml_enabled" value="1" <?= $samlOn ? 'checked' : '' ?> class="<?= $check ?>">
          <span class="text-[13px] font-medium text-ink"><?= lang('Admin.identity.saml.show') ?></span>
          <span class="text-[12px] text-muted"><?= lang('Admin.identity.saml.showSub') ?></span>
        </label>

        <div class="sm:col-span-2 rounded-lg border border-line bg-canvas p-3">
          <label for="saml_metadata_url" class="<?= $lbl ?>"><?= lang('Admin.identity.saml.import') ?></label>
          <div class="flex flex-wrap gap-2">
            <input form="samlFetch" id="saml_metadata_url" name="saml_metadata_url" placeholder="https://idp.example.com/metadata" class="<?= $inputCls ?> font-mono text-[12px] flex-1 min-w-[240px]">
            <?= th_btn(esc(lang('Admin.identity.saml.fetch')), 'type="submit" form="samlFetch"', 'ghost', '', 'md') ?>
          </div>
          <p class="<?= $hint ?>"><?= lang('Admin.identity.saml.fetchHint') ?></p>
        </div>

        <label class="block sm:col-span-2">
          <span class="<?= $lbl ?>"><?= lang('Admin.identity.saml.idpEntity') ?></span>
          <input name="saml_idp_entity_id" value="<?= $s('saml_idp_entity_id') ?>" placeholder="https://idp.example.com/entity" class="<?= $inputCls ?> font-mono text-[12px]">
        </label>
        <label class="block sm:col-span-2">
          <span class="<?= $lbl ?>"><?= lang('Admin.identity.saml.idpSso') ?></span>
          <input name="saml_idp_sso_url" value="<?= $s('saml_idp_sso_url') ?>" placeholder="https://idp.example.com/sso/saml" class="<?= $inputCls ?> font-mono text-[12px]">
        </label>
        <div class="sm:col-span-2">
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.saml.idpCert') ?></span>
          <textarea name="saml_idp_x509cert" rows="4" placeholder="-----BEGIN CERTIFICATE-----" class="<?= $inputCls ?> font-mono text-[12px] leading-snug"><?= esc($settings['saml_idp_x509cert'] ?? '') ?></textarea></label>
          <p class="<?= $hint ?>"><?= lang('Admin.identity.saml.idpCertHint') ?></p>
        </div>
        <div>
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.saml.spEntity') ?></span>
          <input name="saml_sp_entity_id" value="<?= $s('saml_sp_entity_id') ?>" placeholder="<?= esc($samlEntityId) ?>" class="<?= $inputCls ?> font-mono text-[12px]"></label>
          <p class="<?= $hint ?>"><?= lang('Admin.identity.saml.spEntityHint') ?></p>
        </div>
        <label class="block">
          <span class="<?= $lbl ?>"><?= lang('Admin.identity.buttonLabel') ?></span>
          <input name="saml_button_label" value="<?= $s('saml_button_label') ?>" placeholder="<?= esc(lang('Admin.identity.signInWith', ['SSO']), 'attr') ?>" maxlength="40" class="<?= $inputCls ?>">
        </label>

        <div class="sm:col-span-2 text-[11px] font-semibold uppercase tracking-[.09em] text-faint mt-1"><?= lang('Admin.identity.saml.attrMapping') ?></div>
        <label class="block">
          <span class="<?= $lbl ?>"><?= lang('Admin.identity.saml.emailAttr') ?></span>
          <input name="saml_attr_email" value="<?= $s('saml_attr_email') ?>" placeholder="<?= esc(lang('Admin.identity.saml.emailAttrPlaceholder'), 'attr') ?>" class="<?= $inputCls ?> font-mono text-[12px]">
        </label>
        <label class="block">
          <span class="<?= $lbl ?>"><?= lang('Admin.identity.saml.nameAttr') ?></span>
          <input name="saml_attr_name" value="<?= $s('saml_attr_name') ?>" placeholder="displayName" class="<?= $inputCls ?> font-mono text-[12px]">
        </label>

        <div class="sm:col-span-2 text-[11px] font-semibold uppercase tracking-[.09em] text-faint mt-1"><?= lang('Admin.identity.saml.roleMapping') ?></div>
        <div class="grid grid-cols-[1fr_1fr] gap-2">
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.saml.agentAttr') ?></span><input name="saml_agent_attr" value="<?= $s('saml_agent_attr') ?>" placeholder="groups" class="<?= $inputCls ?> font-mono text-[12px]"></label>
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.containsValue') ?><span class="sr-only"> <?= lang('Admin.identity.saml.srAgent') ?></span></span><input name="saml_agent_value" value="<?= $s('saml_agent_value') ?>" placeholder="servicedesk" class="<?= $inputCls ?> font-mono text-[12px]"></label>
        </div>
        <div class="grid grid-cols-[1fr_1fr] gap-2">
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.saml.adminAttr') ?></span><input name="saml_admin_attr" value="<?= $s('saml_admin_attr') ?>" placeholder="groups" class="<?= $inputCls ?> font-mono text-[12px]"></label>
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.containsValue') ?><span class="sr-only"> <?= lang('Admin.identity.saml.srAdmin') ?></span></span><input name="saml_admin_value" value="<?= $s('saml_admin_value') ?>" placeholder="it-admins" class="<?= $inputCls ?> font-mono text-[12px]"></label>
        </div>
        <p class="sm:col-span-2 <?= $hint ?> mt-0!"><?= esc(lang('Admin.identity.saml.roleHint')) ?></p>

        <div class="sm:col-span-2">
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.saml.domains') ?></span>
          <input name="saml_allowed_domains" value="<?= $s('saml_allowed_domains') ?>" placeholder="example.com, example.co.uk" class="<?= $inputCls ?> font-mono text-[12px]"></label>
          <p class="<?= $hint ?>"><?= lang('Admin.identity.saml.domainsHint') ?></p>
        </div>
        <label class="sm:col-span-2 flex items-center gap-2.5 rounded-lg border border-line bg-canvas p-3 cursor-pointer">
          <input type="checkbox" name="saml_autoprovision" value="1" <?= ($settings['saml_autoprovision'] ?? '1') === '1' ? 'checked' : '' ?> class="<?= $check ?>">
          <span class="text-[13px] font-medium text-ink"><?= lang('Admin.identity.autoprovision') ?></span>
          <span class="text-[12px] text-muted"><?= lang('Admin.identity.saml.autoSub') ?></span>
        </label>
        <label class="sm:col-span-2 flex items-center gap-2.5 rounded-lg border border-line bg-canvas p-3 cursor-pointer">
          <input type="checkbox" name="saml_allow_idp_initiated" value="1" <?= ($settings['saml_allow_idp_initiated'] ?? '0') === '1' ? 'checked' : '' ?> class="<?= $check ?>">
          <span class="text-[13px] font-medium text-ink"><?= lang('Admin.identity.saml.idpInitiated') ?></span>
          <span class="text-[12px] text-muted"><?= lang('Admin.identity.saml.idpInitiatedSub') ?></span>
        </label>

        <div class="sm:col-span-2 rounded-lg border border-line bg-canvas p-3">
          <div class="text-[11px] font-semibold uppercase tracking-[.09em] text-faint mb-1.5"><?= lang('Admin.identity.setup') ?></div>
          <ol class="text-[13px] text-ink-500 leading-relaxed list-decimal ml-4 space-y-1">
            <li><?= lang('Admin.identity.saml.step1') ?>
              <div class="mt-1"><code class="font-mono text-[12px] bg-white border border-line rounded-sm px-1.5 py-0.5 select-all"><?= esc($samlMetadataUrl) ?></code></div>
            </li>
            <li><?= lang('Admin.identity.saml.step2') ?>
              <div class="mt-1 space-y-1">
                <div><code class="font-mono text-[12px] bg-white border border-line rounded-sm px-1.5 py-0.5 select-all"><?= esc($samlAcsUrl) ?></code></div>
                <div><code class="font-mono text-[12px] bg-white border border-line rounded-sm px-1.5 py-0.5 select-all"><?= esc($samlEntityId) ?></code></div>
              </div>
            </li>
            <li><?= lang('Admin.identity.saml.step3') ?></li>
          </ol>
        </div>
      </div>
      <div class="<?= $footer ?>">
        <span class="text-[12px] text-muted"><?= lang('Admin.identity.saml.footer') ?></span>
        <div class="flex-1"></div>
        <?= th_btn(esc(lang('Admin.identity.saveSettings')), 'type="submit"', 'brand', '', 'md') ?>
      </div>
      </fieldset>
    </section>
  </form>
  <form method="post" action="<?= site_url('app/admin/identity/saml/fetch-metadata') ?>" id="samlFetch"><?= csrf_field() ?></form>

  <!-- ============ LDAP / Active Directory ============ -->
  <form method="post" action="<?= site_url('app/admin/identity/ldap') ?>">
    <?= csrf_field() ?>
    <section class="bg-white border border-line rounded-xl shadow-card">
      <?= th_card_head(esc(lang('Admin.identity.ldap.title')), '<span class="' . ($ldapOn && $ldapAvailable ? 'text-brand' : 'text-faint') . ' font-semibold">' . ($ldapAvailable ? ($ldapOn ? lang('Admin.identity.state.enabled') : lang('Admin.identity.state.disabled')) : lang('Admin.identity.state.unavailable')) . '</span>') ?>
      <?php if (! $ldapAvailable): ?>
      <div class="mx-4 mt-4 rounded-lg border border-alert/40 bg-alert/5 px-3.5 py-3 text-[13px] text-ink flex items-start gap-2.5">
        <span class="text-alert mt-0.5"><?= th_icon('warn', 'w-4 h-4') ?></span>
        <div><b><?= lang('Admin.identity.ldap.missing') ?></b> <span class="text-muted"><?= lang('Admin.identity.ldap.missingSub', ['<code class="font-mono">extension=ldap</code>', '<code class="font-mono">php-ldap</code>']) ?></span></div>
      </div>
      <?php endif ?>
      <fieldset <?= $ldapAvailable ? '' : 'disabled' ?> class="<?= $ldapAvailable ? '' : 'opacity-60' ?>">
      <div class="p-4 grid sm:grid-cols-2 gap-3.5">
        <label class="sm:col-span-2 flex items-center gap-2.5 rounded-lg border border-line bg-canvas p-3 cursor-pointer">
          <input type="checkbox" name="ldap_enabled" value="1" <?= $ldapOn ? 'checked' : '' ?> class="<?= $check ?>">
          <span class="text-[13px] font-medium text-ink"><?= lang('Admin.identity.ldap.enable') ?></span>
          <span class="text-[12px] text-muted"><?= lang('Admin.identity.ldap.enableSub', ['<code class="font-mono">ldap</code>']) ?></span>
        </label>
        <div class="grid grid-cols-[1fr_90px_130px] gap-2 sm:col-span-2">
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.ldap.host') ?></span><input name="ldap_host" value="<?= $s('ldap_host') ?>" placeholder="dc01.corp.example.com" class="<?= $inputCls ?> font-mono text-[12px]"></label>
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.ldap.port') ?></span><input name="ldap_port" value="<?= $s('ldap_port') ?>" placeholder="389" inputmode="numeric" class="<?= $inputCls ?> font-mono text-[12px]"></label>
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.ldap.encryption') ?></span><select name="ldap_encryption" class="<?= $inputCls ?>"><?php foreach (['none' => lang('Admin.identity.ldap.encNone'), 'starttls' => 'StartTLS', 'ldaps' => 'LDAPS (636)'] as $v => $l): ?><option value="<?= $v ?>" <?= ($settings['ldap_encryption'] ?? 'none') === $v ? 'selected' : '' ?>><?= $l ?></option><?php endforeach ?></select></label>
        </div>
        <div>
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.ldap.bindDn') ?></span>
          <input name="ldap_bind_dn" value="<?= $s('ldap_bind_dn') ?>" placeholder="svc-tickethub@corp.example.com" class="<?= $inputCls ?> font-mono text-[12px]"></label>
          <p class="<?= $hint ?>"><?= lang('Admin.identity.ldap.bindDnHint') ?></p>
        </div>
        <label class="block">
          <span class="<?= $lbl ?>"><?= lang('Admin.identity.ldap.bindPassword') ?></span>
          <input name="ldap_bind_password" type="password" value="" autocomplete="new-password" placeholder="<?= ($settings['ldap_bind_password'] ?? '') !== '' ? esc(lang('Admin.identity.secretSaved'), 'attr') : '' ?>" class="<?= $inputCls ?>">
        </label>
        <label class="block sm:col-span-2">
          <span class="<?= $lbl ?>"><?= lang('Admin.identity.ldap.baseDn') ?></span>
          <input name="ldap_base_dn" value="<?= $s('ldap_base_dn') ?>" placeholder="OU=Staff,DC=corp,DC=example,DC=com" class="<?= $inputCls ?> font-mono text-[12px]">
        </label>
        <div class="sm:col-span-2">
          <label class="block"><span class="<?= $lbl ?>"><?= lang('Admin.identity.ldap.userFilter') ?></span>
          <input name="ldap_user_filter" value="<?= $s('ldap_user_filter', \App\Libraries\Ldap::DEFAULT_FILTER) ?>" class="<?= $inputCls ?> font-mono text-[12px]"></label>
          <p class="<?= $hint ?>"><?= lang('Admin.identity.ldap.filterHint', ['<code class="font-mono">{login}</code>']) ?></p>
        </div>

        <div class="sm:col-span-2 text-[11px] font-semibold uppercase tracking-[.09em] text-faint mt-1"><?= lang('Admin.identity.ldap.attrsTitle') ?></div>
        <div class="sm:col-span-2 grid grid-cols-2 md:grid-cols-5 gap-2">
          <?php foreach ([['ldap_attr_email', lang('Common.label.email'), 'mail'], ['ldap_attr_name', lang('Common.label.name'), 'displayName'], ['ldap_attr_title', lang('Admin.identity.ldap.jobTitle'), 'title'], ['ldap_attr_phone', lang('Admin.identity.ldap.phone'), 'telephoneNumber'], ['ldap_attr_dept', lang('Admin.identity.ldap.department'), 'department']] as [$k, $label, $ph]): ?>
          <label class="block"><span class="<?= $lbl ?>"><?= $label ?></span><input name="<?= $k ?>" value="<?= $s($k) ?>" placeholder="<?= $ph ?>" class="<?= $inputCls ?> font-mono text-[12px]"></label>
          <?php endforeach ?>
        </div>

        <div class="sm:col-span-2 text-[11px] font-semibold uppercase tracking-[.09em] text-faint mt-1"><?= lang('Admin.identity.ldap.roleMapping') ?></div>
        <label class="block">
          <span class="<?= $lbl ?>"><?= lang('Admin.identity.ldap.agentGroup') ?></span>
          <input name="ldap_agent_group_dn" value="<?= $s('ldap_agent_group_dn') ?>" placeholder="CN=Service Desk,OU=Groups,DC=corp,DC=example,DC=com" class="<?= $inputCls ?> font-mono text-[12px]">
        </label>
        <label class="block">
          <span class="<?= $lbl ?>"><?= lang('Admin.identity.ldap.adminGroup') ?></span>
          <input name="ldap_admin_group_dn" value="<?= $s('ldap_admin_group_dn') ?>" placeholder="CN=IT Admins,OU=Groups,DC=corp,DC=example,DC=com" class="<?= $inputCls ?> font-mono text-[12px]">
        </label>
        <p class="sm:col-span-2 <?= $hint ?> mt-0!"><?= lang('Admin.identity.ldap.roleHint', ['<code class="font-mono">memberOf</code>']) ?></p>

        <label class="sm:col-span-2 flex items-center gap-2.5 rounded-lg border border-line bg-canvas p-3 cursor-pointer">
          <input type="checkbox" name="ldap_create_users" value="1" <?= ($settings['ldap_create_users'] ?? '1') === '1' ? 'checked' : '' ?> class="<?= $check ?>">
          <span class="text-[13px] font-medium text-ink"><?= lang('Admin.identity.ldap.create') ?></span>
          <span class="text-[12px] text-muted"><?= lang('Admin.identity.ldap.createSub') ?></span>
        </label>
      </div>
      <div class="<?= $footer ?>">
        <span class="text-[12px] text-muted"><?= lang('Admin.identity.ldap.footer') ?></span>
        <div class="flex-1"></div>
        <?= th_btn(esc(lang('Admin.identity.ldap.test')), 'type="submit" form="ldapTest"', 'ghost', '', 'md') ?>
        <?= th_btn(esc(lang('Admin.identity.saveSettings')), 'type="submit"', 'brand', '', 'md') ?>
      </div>
      </fieldset>
    </section>
  </form>
  <form method="post" action="<?= site_url('app/admin/identity/ldap/test') ?>" id="ldapTest" class="hidden"><?= csrf_field() ?></form>
</div>

<script<?= \App\Libraries\Csp::attr() ?>>
(function () {
  var presets = {
    google:   { issuer: 'https://accounts.google.com', scopes: 'openid profile email', label: <?= th_js(lang('Admin.identity.signInWith', ['Google'])) ?> },
    okta:     { issuer: 'https://YOUR-ORG.okta.com', scopes: 'openid profile email groups', label: <?= th_js(lang('Admin.identity.signInWith', ['Okta'])) ?> },
    keycloak: { issuer: 'https://KEYCLOAK-HOST/realms/REALM', scopes: 'openid profile email', label: <?= th_js(lang('Admin.identity.signInWith', ['SSO'])) ?> }
  };
  document.querySelectorAll('#oidcForm [data-preset]').forEach(function (b) {
    b.addEventListener('click', function () {
      var p = presets[b.dataset.preset];
      document.getElementById('oidc_issuer').value = p.issuer;
      document.getElementById('oidc_scopes').value = p.scopes;
      var l = document.getElementById('oidc_button_label');
      if (!l.value) l.value = p.label;
      document.getElementById('oidc_issuer').focus();
    });
  });
})();
</script>
