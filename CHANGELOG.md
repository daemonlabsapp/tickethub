# Changelog

All notable changes to TicketHub are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
Upgrade notes for operators live in [docs/UPGRADING.md](docs/UPGRADING.md).

## [Unreleased]

### Security

- **Security audit (December 2026): the findings are fixed.** The ones
  that change what people see or what an administrator has to do:
  - **CodeIgniter 4.7.7.** The bundled framework is updated, which closes
    the X-Forwarded-For spoofing it fixes.
  - **Mail from an unverified sender is marked.** When a trusted mail
    server is named (IMAP or webhook), a message whose
    `Authentication-Results` shows no DMARC or aligned DKIM pass for its
    From domain gets a "Sender not verified" note on the ticket. Its Cc
    addresses are not copied, and staff addresses are never matched from
    it. **Admin → Email settings → Inbound email → Unverified senders**
    can drop such mail instead. The From header is read the way mail
    clients read it, so a quoted name such as `"ceo@example.com"
    <x@evil.test>` no longer passes for the address inside the quotes.
  - **Limits on incoming mail.** At most 20 attachments and 40 MB per
    message, and message bodies over 60 KB are shortened with a note. HTML
    mail is converted in linear time. A web form or API body over the
    limit is refused with a message instead of being cut silently.
  - **Rating links go to the requester only.** Watchers and Cc'd people
    get the email without the satisfaction links. Only the requester can
    rate, once, and add one comment within seven days.
  - **Deleting tickets is for supervisors and administrators.** Agents
    no longer see Delete. A bulk delete is capped at 50 tickets and five
    runs a minute.
  - **Organization sharing covers requesters only.** Staff accounts in an
    organization no longer see its tickets through the portal, and
    auto-assign by domain adds requesters only.
  - **An approved change that is edited goes back for approval.** Edits
    are allowed only while a change awaits approval, is rejected or is
    scheduled; every edit is in the audit trail.
  - **Sign-in and sessions.** A browser session ends after seven days
    whatever its activity. "Remember me" lasts seven days for staff and
    one day for accounts that sign in through LDAP, Entra, OIDC or SAML
    (30 days for local requester accounts, as before). Admin pages that
    manage people, identity providers and API tokens ask you to confirm
    your password (or a 2FA code) if you have not signed in in the last
    15 minutes. Turning on 2FA needs your password, a 2FA code works only
    once, and you get an email when your password or 2FA changes.
  - **API tokens.** A new token always expires: 90 days unless you choose,
    at most 365. A token stops working for good when its person's role
    changes. Only an Administrator token can update users. A requester's
    token no longer sees organization notes.
  - **Identity providers.** LDAP uses StartTLS unless you choose otherwise,
    and saving it unencrypted warns you. New OIDC and SAML setups do not
    create accounts on first sign-in until you turn that on, and saving
    with it on and no allowed domains warns you.
  - **Knowledge base and Markdown.** Images are shown only from this site
    (an image from elsewhere is replaced by its alt text), links starting
    with `//` are removed, and the page policy no longer loads remote
    images. Article bodies are cleaned when shown as well as when saved.
  - **Webhooks** carry `X-TicketHub-Timestamp` and
    `X-TicketHub-Signature-V2`, a signature over the timestamp and body, so
    receivers can refuse replays. For a target on a private network only
    the response status is stored.
  - **Audit trail and data.** Each entry records the IP address and
    browser. Anonymising a person removes their Cc entries. Retention that
    keeps attachment files now really keeps them, in
    `writable/uploads/retained`. A personal data export leaves out
    internal notes.
  - **Smaller fixes.** A pasted image opens only for staff and the person
    who pasted it; a language link from another site no longer changes
    your saved language; `%` and `_` in a search box match themselves;
    concurrent wrong passwords are counted exactly; the Docker image trusts
    forwarded addresses only from its own network, and its entrypoint no
    longer follows a symbolic link planted in `writable/`.

## [1.2.2] - 2026-12-07

Fixes from an audit of the public demo: a stranger can no longer keep an
account's owner locked out. Four smaller fixes: Apache's version on its
error pages, rejected URLs filling the log, a redirect that dropped HTTPS,
and the API description missing from the Docker image. No migrations and
no settings to change. **TicketHub has moved to
[github.com/daemonlabsapp/tickethub](https://github.com/daemonlabsapp/tickethub)**,
and its Docker images with it: Docker users need the new `compose.yaml`
(see [docs/UPGRADING.md](docs/UPGRADING.md)).

### Changed

- **TicketHub now lives under the Daemon Labs organization on GitHub.** The
  repository is `github.com/daemonlabsapp/tickethub`; old links redirect.
  The Docker images are `ghcr.io/daemonlabsapp/tickethub` and
  `ghcr.io/daemonlabsapp/tickethub-caddy` from 1.2.2 on. 1.2.1 and earlier
  stay at `ghcr.io/iamtherealtim/…` but get no new releases. The website
  and guide moved to
  [tickethub.daemonlabs.app](https://tickethub.daemonlabs.app/).

### Security

- **A stranger can no longer lock you out of your own account.** Ten wrong
  passwords for an address, from anywhere, pause its sign-in for 15
  minutes. That still holds, but a browser that has completed a sign-in to
  the account before now keeps its own count of failures, so its owner
  can still sign in, change the password and confirm 2FA changes while
  the account is paused. Browsers that have never signed in to the
  account (a new computer, a private window, cleared cookies) still wait
  out the pause. The browser is remembered with a new `th_device` cookie
  for 180 days, from its first sign-in after the upgrade. It skips no
  password, 2FA or rate-limit check.

### Fixed

- **Apache no longer names its version on its own error pages.** The
  image's `ServerTokens Prod` and `ServerSignature Off` loaded before
  Debian's `security.conf`, which turned them back to `OS` and `On`.
- **Requests with a disallowed character in the URL no longer fill the
  log.** Each one wrote a critical entry with a stack trace; 400 responses
  are now left out of the log, like 404s.
- **The trailing-slash redirect stays on HTTPS behind a proxy.** Behind
  the bundled Caddy or another TLS proxy, `/portal/` redirected to
  `http://…/portal`.
- **`/api/openapi.json` works in the Docker image.** The API description
  was left out of the image, so the URL answered "not found".

## [1.2.1] - 2026-12-06

Security fixes from a review of 1.2.0. **If you take email through the
inbound webhook, fill in its new Trusted mail server field after
upgrading**, or mail from staff addresses that arrives through it won't be
filed (see [docs/UPGRADING.md](docs/UPGRADING.md)).

### Security

- **The inbound email webhook trusts only the mail server you name.** Mail
  claiming to come from a staff address used to be filed as that person
  when any `Authentication-Results` header the relay passed on showed a
  DMARC or DKIM pass. The sender can write that header too. Like the IMAP
  mailbox, the webhook now has a **Trusted mail server** field (Admin →
  Email settings → Inbound email). Only the topmost
  `Authentication-Results` stamped with that name counts, and a header can
  be passed as a list, topmost first, so the relay can pass them all.
  **Until the field is filled in, mail from staff addresses sent through
  the webhook is not filed.** Requesters are unaffected.
- **OIDC and PDQ Connect requests stay on the address that was checked.**
  Discovery, signing keys, token, user info and every PDQ call now connect
  only to the address the outbound check approved, so a DNS answer that
  changes after the check can't send them, or the client secret, access
  token or API key they carry, inside the network. They no longer follow
  redirects. Certificate and host name checks are unchanged.
- **Required 2FA covers attachments.** Someone who must enrol in
  two-factor authentication can't download attachments until they have.
  API tokens are not covered by the browser 2FA rule: an administrator
  issues each one, and the Admin page and guide now say so.

### Documentation

- **`LICENSE` is now the plain MIT text**, so GitHub and other tools
  recognise it. CodeIgniter's own MIT licence, which used to be appended
  there, is in `system/LICENSE`.
- **The website has Open Graph tags, a share image and a sitemap**, and the
  README opens with a short summary and a screenshot.

## [1.2.0] - 2026-12-06

Email from any IMAP mailbox and sending through Microsoft 365; Cc, branding,
managed categories, CSV import, shared organization tickets and custom
report periods; the whole interface in French; a database that enforces its
own relationships; and a round of security fixes. **The upgrade rebuilds
every table: back up first and allow time on a large database** (see
[docs/UPGRADING.md](docs/UPGRADING.md)).

### Added

- **IMAP mailbox intake** (Admin → Email settings → IMAP mailbox). Any IMAP
  server (Gmail, Fastmail, Dovecot…) can now feed tickets and replies, not
  only Microsoft 365. Unread mail is filed and marked read; nothing is
  deleted. Connections use SSL/TLS or STARTTLS with certificate checks, and
  messages over 25 MB are left in the mailbox. Mail from staff addresses is
  filed only when the mail server you name as trusted confirms the sender,
  because the sender can forge any other `Authentication-Results` header.
  It needs no extra PHP extension or Composer package.
- **Admin → Single sign-on: "Create an account on first sign-in" for OIDC
  and SAML**, matching the existing Entra switch. It's on by default; turn it
  off to let only people with an existing TicketHub account sign in.
- **SLA policies can name the priority they apply to** (Admin → SLA
  policies → Applies to priority). Before, a policy only applied when its
  name contained a priority word, so a policy called "Gold" never set due
  dates. Policies left on "Any" still match by a whole priority word in the
  name, and the upgrade fills the field in from existing names.
- **Send mail through Microsoft 365 (Graph API)** instead of SMTP (Admin →
  Email settings → Outgoing email → Send through). It uses the Single sign-on
  app registration with the `Mail.Send` application permission, so it keeps
  working as Microsoft retires SMTP basic authentication. The test email
  shows Microsoft's error message when a send fails.
- **Ticket categories are managed in Admin** (Ticket setup → Categories):
  add, rename, reorder, deactivate, choose the default, and delete a
  category nothing uses. Renaming updates existing tickets, templates,
  routing rules and automation conditions. A deactivated category stays on
  its tickets and in filters. Types and statuses stay fixed, because they
  drive ticket numbers, approvals, the SLA clock and automations.
- **Import people from a CSV file** (Admin → People & access → Import
  people). A preview marks every row create, update, skip or error before
  anything is saved. "Update existing people" changes names and details but
  never roles or passwords, organizations can be created on the way, and
  administrators are still added one at a time. Up to 5,000 rows.
- **Branding** (Admin → Platform & security → Branding): service name,
  subtitle, sign-in headline and tagline, logo and favicon (PNG, JPEG or
  WebP, re-encoded on upload; never SVG) and a brand colour. The colour
  restyles both themes and notification emails, picks readable button text,
  and refuses colours too light to read. Footers keep "Powered by TicketHub".
- **Organizations can share tickets** (Admin → Organizations → "Members can
  see each other's tickets", off by default). Members then see and answer
  each other's tickets in the portal, by email and with API tokens; "My
  tickets" gets a Mine / My organization switch. Internal notes stay hidden,
  only the person who raised a ticket can rate or reopen it, and they are
  emailed when a colleague replies.
- **Custom report periods** (Reports → Custom…): a From and To date, read in
  the display timezone with both days included, up to 3 years, in a URL you
  can share. A new "Raised and resolved" chart groups by day, week or month
  to suit the period, and the CSV export follows the same range.
- **Cc on tickets.** A ticket can copy up to 10 email addresses: the other
  people on the To and Cc lines of the email that opened it (IMAP, Microsoft
  365 or the webhook's new `to`/`cc` fields), and any an agent adds in the
  sidebar. Copied people get the requester's emails and can reply by email,
  but never see private notes or rating links. The API returns and accepts
  `cc` (agents only).
- **Language saved per person.** The account menu offers Automatic, English
  or Français, saved to the account, so the choice follows you to another
  browser.
- **"Someone else is on this ticket" warnings.** The ticket page shows when
  another agent is viewing it or writing a reply. A public reply is held
  back, with your text kept, if the requester or another agent replied or
  the status changed while you were writing. Private notes are never held.

### Changed

- **The database enforces its own relationships.** 55 foreign keys tie
  tickets to their messages, tasks, watchers, Cc, time and approvals (deleted
  together), and optional links (assignee, problem, KB article) to the rows
  they point at (cleared when those go). The upgrade first tidies rows that
  point at nothing; it may add an "Unknown user" account or a "Service Desk"
  group to hold them. Missing indexes were added for the queue, SLA sorting,
  remember-me sign-in, password resets and webhook de-duplication.
- **One collation everywhere.** Tables and the connection use
  `utf8mb4_unicode_ci` (Docker already did); deliberate binary columns keep
  theirs. If two category or organization names only differ in a way the new
  collation treats as equal, the second is renamed; any other clash stops the
  migration and lists the rows to fix. Priority is the same ENUM in every
  table. **These migrations rebuild every table: allow time on a large
  database, and back up first.**
- **Fonts are self-hosted.** IBM Plex Sans, IBM Plex Mono and Archivo ship in
  `public/assets/fonts` (SIL Open Font License); pages make no requests to
  Google, and the Content-Security-Policy no longer allows its domains.
- **Accessibility.** Skip links and a `<main>` landmark on every page;
  `aria-current` in the navigation; the phone menu can be followed by screen
  readers and the keyboard; dialogs keep focus inside, return it to the button
  that opened them, and don't throw away a half-filled form on Escape; admin
  and queue lists are announced as tables; priority dots carry text; toasts are
  announced, and error toasts stay until dismissed.
- **French covers the scripts too.** Buttons, menus, confirm dialogs, toasts,
  the Markdown editor, toggles, pickers and address errors that were still
  English in a French interface are translated.
- **Commands report failure.** Every `spark` command exits non-zero when it
  fails; `tickets:cron` no longer exits 0 when it can't take its lock, a step
  fails or the IMAP mailbox refuses the connection.
- **Logs are pruned.** `tickethub:retention` deletes daily logs older than 30
  days (Admin → Data, or `--log-days`) and starts a new `cron.log` after 5 MB;
  the Docker scheduler caps it too.
- **Docker:** MariaDB is pinned to the 11.8 LTS line with automatic system
  table upgrades, `.env.example` pins `TICKETHUB_VERSION=1.2`, the cache is
  cleared after migrations, and code changes no longer re-run the Composer
  install when the image is built.
- **Coding standard and static analysis.** The code follows the CodeIgniter
  coding standard and passes PHPStan (level 6, CodeIgniter extension, no
  baseline); CI checks both (`composer cs`, `composer analyse`).
- **The dashboard, reports and API ticket list are calculated in the
  database** instead of loading every ticket, so they stay fast on large desks.
  The figures are unchanged.
- **One set of sign-in rules for every identity provider.** Microsoft Entra,
  OpenID Connect / Google, SAML and LDAP create and link accounts through the
  same code. As a result: an administrator account is never linked by email to
  a sign-in method it has not used before (only LDAP did this); an OpenID
  Connect or SAML account is still recognised after the person's email changes
  at the provider (it used to get a second account); the audit log records when
  an Entra account is first linked and when Entra or LDAP sign-in is refused
  because account creation is switched off.
- **Users, organizations, tickets and assets are checked by models** before
  they are stored, so the admin forms, the API, imports and sign-in apply the
  same rules. Emails longer than 150 characters and organization domains longer
  than 190 are refused with a message instead of being cut short; an asset type
  that is not on the list is refused.
- **Approval decisions are linked to their ticket note** instead of being
  recognised by the note's English wording (a migration links existing notes),
  so `ticket.approved` / `ticket.rejected` webhooks no longer depend on the
  text.
- **Outgoing mail checks every address.** Each To and Cc must be one plain
  address, and saving Admin → Email settings refuses an invalid From
  address instead of storing it.
- **Late tickets are marked on the left edge.** The ticket list no longer
  draws a full-width SLA bar under each row, which read as a red underline.
  Tickets close to their resolution target get an amber edge, past-due
  ones a red edge, and on-track ones none; the dashboard queue does the
  same. While time is still running, a short bar under the SLA time shows
  how much is used. Hovering a requester, assignee or the line under the
  subject shows the full text when it is cut off.
- **Interface design pass.** A review of the whole interface, in both
  themes and at phone width, led to these changes:
  - **Colour and type.** Light-mode secondary text and amber text now meet
    contrast. Dark mode no longer turns the bulk-action bar, the "New"
    status or selected tabs near-white. Status colours are distinct (New
    blue, Open neutral, Pending violet, Resolved green, Closed grey), and
    amber is kept for High priority and SLA warnings. Brand green is the
    one primary button colour. Text sizes are down to an eight-step scale,
    which CI enforces.
  - **Ticket page.** The assignee no longer shows "Unassigned" when it is
    a deactivated agent. Merge, Save as template and Delete moved into a
    More menu. The sidebar starts with SLA and Requester. Empty cards fold
    into one "Add to this ticket" row. Details choices save as they change. Private-note
    mode is clearly tinted. Automation events read as plain sentences.
  - **Queue.** One-row filters with a More filters panel and removable
    chips, and a Filters button on phones. Rows say "Breached 3d ago" or
    "Due in 2h 10m", and older timestamps show as dates. There is a
    compact density option. Delete sits apart in the bulk bar.
  - **Overlays.** The row menu, notifications and account menu are now
    anchored dropdowns. Ctrl+K works from the keyboard: arrows move, Enter
    opens, and results are grouped. Notifications group repeats, show
    times and unread state, and have "Mark all read".
  - **New ticket.** The requester starts empty, with type-ahead search.
    Description comes right after it.
  - **Admin.** Sections are grouped, with a section picker on phones, and
    the page no longer scrolls sideways. Active switches are named, ask
    before deactivating a person, and are disabled on your own account.
  - **Dashboard and reports.** The dashboard is reordered, with
    announcements at the top. Reports adds 6- and 12-month ranges and
    empty states on every card.
  - **Portal.** On phones the navigation is a bottom tab bar. New request
    has no preselected area, a "My devices" picker and an attachment drop
    zone. The knowledge base page has a search box. Overdue tickets get a
    calmer message.
  - **Sign-in and notification settings.** The demo box matches the real
    password case and role names. Notification settings are one row per
    event.
  - **Accessibility.** Form labels are linked to their fields throughout,
    and icon-only buttons have names.
  - **French.** The whole interface is now translated: the portal, the
    queue and ticket page, problems, changes, assets, the knowledge base,
    the catalog, reports, account pages and the Admin area.
- **Language order.** A language picked in the account menu lasts for the
  browser session; otherwise the browser's language is used if TicketHub
  has it, then the site default (Admin → Business hours). Before, the site
  default always won over the browser's language.
- **The inbound email webhook says which format it takes.** It accepts only
  TicketHub's own JSON body, now listed field by field in the README. A
  form-encoded post (a mail provider's native inbound-parse webhook) gets a
  415 that says a relay is needed, instead of "empty message".
- **The framework's sample "Welcome" page and controller are gone.** The
  default route is the sign-in page.
- **Requesters reopen tickets only within the reopen window.** A resolved
  ticket can be reopened by replying in the portal only within the admin's
  reopen window (Admin → Email settings, the same setting email replies
  use). Previously the portal hard-coded 5 days in the page and enforced
  nothing on the server. Closed tickets aren't reopened from the portal.
- **Merging tickets from different requesters keeps the source internal.**
  The merged ticket's messages become internal notes and its watchers are
  not copied, so neither requester sees the other's conversation or
  attachments. The agent sees a note saying so.

### Fixed

- **New installs store the inbound email secret encrypted.** An earlier
  migration wrote it straight to the database, so every new install showed
  Admin's "stored unencrypted" warning from the first sign-in. A migration
  now encrypts any secret setting still stored as plain text, without
  changing its value, and `php spark tickethub:setup` does the same if the
  encryption key is added after migrating.
- **Demo data: incidents are linked to their problems** (INC-2098 to
  PRB-0044, INC-2090 to PRB-0041). The link was made in a migration, which
  runs before the demo data exists, so it never happened.
- **New installs send their core emails.** "Ticket received", "Agent
  replied", "Resolution confirmed" (with the rating links), "Assignment notice"
  and "SLA breach warning" only existed in the demo data, so a real install
  never sent them. A migration now creates them, with bodies, and fills in
  empty bodies without touching ones you edited.
- **Creating or deleting a ticket is all-or-nothing.** A failure part-way
  used to leave a ticket without its description, or delete the ticket while
  leaving some of its rows behind. Email, webhooks and automations run only
  once the ticket is stored.
- **Deleting a team that is still in use is refused**, with a list of what
  uses it (routing rules, catalog items, canned responses, templates, the
  fallback team). Deleting a KB article also removes its votes and its links
  from problems.
- **Ticket search finds subjects with an apostrophe.**
- **Asset forms say why a value was refused** (unknown type, person not
  found) instead of failing with a server error, and raising a ticket from an
  asset uses the default category when Hardware is switched off.
- **The API answers 422, not a server error,** when `PATCH /api/tickets`
  gets a malformed `status`.
- **Microsoft sign-in no longer creates an account for an identity without a
  valid email address.**
- **"Keep me signed in" works more than once.** Signing in from the cookie
  issued a new one that the redirect dropped, so the next visit asked for the
  password again.
- **Resolving a ticket that is already resolved changes nothing**: it no
  longer sends the resolution email again or moves the resolved time (Resolve
  button, status menu, bulk change and rules).
- **Replies through the API behave like the others:** an agent's reply counts
  as the first response, and a requester's reply moves a Pending ticket back to
  Open and restarts the SLA clock.
- **A new desk without teams can take its first ticket.** It goes to a
  "Service Desk" team created for it. A default team setting that names a
  deleted team falls back to the first team, for tickets and for agents added
  by an admin, SSO or LDAP.
- **The portal search works without JavaScript**: pressing Enter shows the
  results on their own page.
- **Adding a team, an SLA or a field, deleting a field and editing an email
  template are recorded in the audit log.**
- **Formatted replies are readable in dark mode** (inline code, links and
  quotes used light-mode colours).
- **Confirming a delete from inside an edit dialog works** (it submitted a
  detached form).
- **Live search, the command palette and pop-ups say when a request fails**
  or the session has expired, instead of doing nothing.
- **Webhooks send every event Admin offers.** `ticket.approved`,
  `ticket.rejected`, `ticket.sla_warning` and `ticket.time_reached` were
  listed under Admin → Webhooks but never sent, and time-based automations
  sent no webhooks at all. A time rule now sends `ticket.time_reached` (plus
  `ticket.sla_warning` when it tests "% of SLA used") and whatever its
  actions did, such as `ticket.closed` or `ticket.escalated`.
- **Automation email actions report a failed send.** "Email the requester"
  and "Email the assignee" logged "emailed" even when mail was off or
  refused; the automation log now says the email was not sent.
- **The agent top bar fits a phone screen.** At 375 px the search box
  pushed the notification bell and account menu off the right edge of every
  agent page. Message headers on the ticket page no longer break the name
  and date over several lines.
- **A requester replying through the API is no longer emailed about their
  own reply.** The reply email now names whoever wrote the reply.
- **Emailed replies from requesters no longer carry the whole quoted
  conversation.** Only agents' replies had their quoted history cut off; a
  requester's reply landed on the ticket with every earlier message repeated
  below it. Now both are trimmed the same way. Forwards are kept whole, and
  so is a reply whose new part would come out empty.
- **Notification settings' In-app switches are honoured.** Kinds switched
  off no longer appear in the notifications panel or count towards the
  bell's badge and dot. Before, the switches were saved but not used.
- **A webhook delivery is sent once.** Two overlapping retry runs could both
  pick up the same delivery; a run now claims it first (for two minutes),
  so the other skips it.
- **Refused attachments are noted on the ticket.** An attachment that was
  too large, empty, unreadable or of a blocked type, from email, Microsoft
  365 or the inbound webhook, was dropped silently. The ticket now gets a
  system note naming the file and why, and the log a warning.
- **New tickets check their priority, type, category and source.** The New
  ticket form warns and the API answers 422 with the allowed values,
  instead of saving a value nothing else recognises.
- **An upload whose file name isn't valid UTF-8** no longer empties the
  message's attachment list. Names are cleaned to valid text, with control
  characters and any path removed.
- **SAML metadata import from Entra ID** failed with "missing … signing
  certificate", because Entra publishes several signing keys. The import now
  takes the one Entra currently signs with.
- **Debug toolbar errors in development**, caused by 1.1.0 enabling
  CodeIgniter's restricted Parser mode. TicketHub uses no Parser templates,
  so the option is back to the framework default.

### Security

- **Anonymising a person scrubs every record that names them.** Audit-log
  and webhook entries containing an address with `_` in it were missed.
- **Pages no longer receive the signed-in person's password hash or 2FA
  secret**: only the account settings code reads them.
- **The sign-in page no longer shows network error details** (internal host
  names) when the identity provider cannot be reached.
- **Every request gets its own script nonce,** also when one PHP worker
  serves many requests.
- **Outbound URLs can't reach loopback or cloud metadata through other
  IPv6 spellings.** With "allow private networks" on, a webhook or
  automation URL such as `http://[::ffff:7f00:1]/` or `http://[0:0:0:0:0:0:0:1]/`
  got past the loopback and metadata block. Addresses are now compared as
  bytes, and IPv6 forms that carry an IPv4 address (mapped, compatible,
  NAT64, 6to4) are checked as that IPv4 address.
- **Content-Security-Policy no longer allows inline or CDN scripts.** Each
  response carries a fresh nonce, every inline script the server writes
  uses it, and inline event handlers are blocked. So script injected
  through an XSS bug doesn't run even if escaping ever misses one. The 2FA
  QR-code library is now self-hosted, which also makes enrolment work on
  air-gapped installs. The API docs page has its own policy, Swagger UI
  is self-hosted too and pinned by Subresource Integrity, and the page no
  longer keeps API tokens in localStorage. Values embedded in inline scripts are encoded so they can't
  break out of the script block.
- **Password guessing is capped per account, whatever IP it comes from.**
  After 10 wrong passwords in 15 minutes, password sign-in to that account
  pauses for 15 minutes. Password-reset emails are capped at 3 per address
  per hour. With an SSO policy on, every failed sign-in shows the same
  message, so the login page no longer reveals which addresses are staff.
- **Password checks inside the app count towards the sign-in limit.**
  Changing your password and confirming your identity before a sensitive
  setting now share the per-account limit with the sign-in page, so they
  can't be used to keep guessing once sign-in has paused.
- **Single sign-on errors show a fixed message.** The identity provider's
  own error text is logged, not shown on the sign-in page.
- **You can't approve a request you raised.** The approver can no longer be
  the requester or the agent who raised the request on their behalf.
- **Rejected service requests stay closed.** Agents, the API, bulk
  actions, portal replies, email replies and automations can no longer
  reopen a rejected request, which then let it be fulfilled with no
  approval. Automations also can't resolve or close a request that is still
  awaiting approval.
- **OIDC never creates an account from an unconfirmed email address**
  (`email_verified`). On providers that allow self-registration, someone
  could otherwise claim `victim@yourco` before the real person had an
  account here.
- **A crafted reply could take a ticket page down.** Thousands of nested
  quote markers exhausted memory on every view of the ticket. Quote nesting
  is now capped, the HTML sanitizer runs once per message, bold parsing is
  linear, and bodies over 100 KB render as plain text.
- **Docker, `upstream` mode:** Caddy passes the app a single,
  right-most-untrusted client address instead of a forwarded chain a client
  could pad. `TICKETHUB_ACME_EMAIL`, `TICKETHUB_UPSTREAM_PROXIES` and the
  certificate file names are validated before they reach the Caddy config.
- **Docker, `internal` mode:** the app container no longer mounts Caddy's
  data volume, which holds the CA's private key. It now gets only the public
  root certificate, through a separate volume. The admin page and
  docs/https.md explain what installing that root on every computer means.
- **Turning on 2FA signs you out everywhere else**, and so does an
  administrator resetting someone's 2FA. Before, sessions that were already
  open stayed signed in without a second factor. Deactivating an account (in
  the Admin area or through the API) now also ends its sessions and
  remembered devices for good, so reactivating it later doesn't bring them
  back.
- **A local password doesn't outlive the move to LDAP.** When an existing
  local account first signs in through the directory, its local password is
  removed. Before, it would start working again if LDAP was turned off, even
  for someone the directory had disabled.
- **Local administrators stay local.** OIDC, SAML and Entra ID no longer link
  an identity to an existing local Administrator just because the email
  matches (LDAP already refused). That account is the way back in when SSO
  breaks, and someone who can create users at the identity provider could
  otherwise take it over. Administrators created through SSO, or already
  linked, are unaffected. To use SSO yourself, sign in to a separate account.
- **An API token can't act as another administrator.** An administrator can
  create tokens that act as themselves, an agent or a supervisor. Tokens that
  already act as another administrator keep working; review them under
  Admin → Integrations.
- **Requester API tokens see what the portal shows.** Before, they also got
  internal system lines (assignments, routing, escalations, automations).
- **`tickethub:setup --force` matches the exact email.** An account whose
  address differs only by accents or case is no longer reset and promoted
  in its place; the command stops and says so.
- **SAML metadata import checks every redirect.** The metadata URL was
  checked, but the SAML library then followed up to five redirects anywhere,
  including internal addresses. TicketHub now fetches the document itself,
  checks and pins every hop, and requires HTTPS throughout.
- **`.env` values can't contain line breaks.** One could end the line and
  add settings of its own. `tickethub:url` and the Docker start refuse such a
  value with a message.
- **Docker: the generated `.env` moved to its own volume.** It now lives in
  `app_config` (`/etc/tickethub`), where the PHP user can read it but can't
  replace it. In `writable/`, the file itself was read-only, but the PHP user
  owned the directory and could swap in a file of its own: another database
  host or another encryption key. On the first start, the existing file is
  copied over with its encryption key. **Use the new
  [`docker/compose.yaml`](docker/compose.yaml)**, which adds the volume. With
  the old one, everything keeps working but the log warns at every start.
- **Docker: PHP no longer announces its version** (`expose_php` is off).
- **Supply chain:** the CI workflow's actions are pinned to commit hashes,
  the base images to digests (Dependabot keeps both current, weekly).
  Published images carry an SBOM and build provenance. Dependabot security
  updates are on for the repository.

### Documentation

- **Website and guide** at
  [tickethub.daemonlabs.app](https://tickethub.daemonlabs.app/),
  published with GitHub Pages from `docs/`: a landing page with a tour of
  the features, and a guide to installing, upgrading and running TicketHub,
  for administrators, agents and requesters, plus the API. Plain HTML with
  no outside requests, in light and dark themes.
- **New screenshots**: 17 screens instead of 4, each in light and dark mode,
  on the website, in the guide and in the README.
  `docs/screenshots/capture.mjs` retakes them; its README explains how.
- **[docs/backup.md](docs/backup.md)**: what to back up (the database,
  attachments and the encryption key), why the key has to be kept separately,
  and how to restore, for manual and Docker installs.

## [1.1.0] - 2026-12-01

The first tagged release, and the first with published Docker images. It
includes everything listed under 1.0.0 below, which was never tagged or
published on its own.

### Added

- **SAML 2.0 single sign-on** — alongside Entra ID, generic OIDC and LDAP.
  Metadata-URL import for the identity provider's entity ID, SSO URL and
  signing certificate, or manual entry; attribute-based role mapping.
  Signature verification is delegated to `onelogin/php-saml` rather than
  hand-rolled; every assertion must be signed. This is the one optional
  feature that needs `composer install` — everything else still runs
  without it.
- **Published Docker images** for amd64 and arm64:
  `ghcr.io/iamtherealtim/tickethub` and `ghcr.io/iamtherealtim/tickethub-caddy`.
  They're built and pushed by CI only after every test, including the
  full-stack test, has passed. Tags: `latest`, `1.1.0`, `1.1`, `1` for
  releases, and `edge` for `main`. Running TicketHub is now two files,
  [`docker/compose.yaml`](docker/compose.yaml) and a `.env`, with no clone or
  build. That's paste-and-deploy in Dockge, Portainer or a TrueNAS custom
  app, whose Update buttons now work. `TICKETHUB_HTTP_BIND` /
  `TICKETHUB_HTTPS_BIND` bind to one IP (e.g. a NAS alias) or another port.
  The site address follows automatically, including the port.
- **HTTPS out of the box with Docker.** A bundled Caddy now sits in front of
  the app on ports 80 and 443. Set `TICKETHUB_DOMAIN` and choose
  `TICKETHUB_TLS`:
  - `auto`: Let's Encrypt.
  - `dns`: Let's Encrypt via Cloudflare, Azure DNS or Route 53, for internal
    sites.
  - `files`: your own or company-CA certificate.
  - `internal`: a self-run authority, with a root-certificate download for
    GPO/Intune.
  - `upstream`: HTTPS is handled in front.

  Misconfigurations stop with a message saying which setting to fix. See
  [docs/https.md](docs/https.md).
- **Admin → Address & HTTPS.** Shows the configured address against how you
  actually reached the page, whether HTTPS and any proxy are working, and the
  certificate's issuer, names and expiry. Every problem comes with the exact
  line that fixes it. It also lists the callback URLs to give Entra, OIDC,
  SAML and the inbound-email service. Administrators see a banner across the
  workspace while something is wrong.
- **`php spark tickethub:url`** shows or sets the site address and trusted
  proxies in `.env`, validates the address, and lists the callback URLs to
  update elsewhere. `tickethub:setup` gains `--url` and asks for the address
  when it's still localhost.

### Changed

- **Docker layout:** the compose file moved to `docker/compose.yaml` and
  pulls published images; `compose.build.yaml` builds from source instead.
  Settings moved from `.env.docker` to a standard `.env` next to the compose
  file, which is what Dockge and Portainer edit. It lives in `docker/`, so it
  doesn't clash with the app's own `.env`. MariaDB's settings come from
  `DB_*` (the separate `MARIADB_*` values are gone), and MariaDB's root
  password is now random, since nothing uses it.

- **PHP 8.3 is now the minimum** (was 8.2, whose security support ends on
  31 December 2026). `public/index.php` and `spark` refuse to start on older
  versions. The Docker image moves to PHP 8.4, and CI tests 8.3, 8.4 and 8.5.
  See [docs/UPGRADING.md](docs/UPGRADING.md) before upgrading a manual
  install.
- **Stylesheet is now built ahead of time with Tailwind CSS v4** instead of
  compiled in the browser by the Tailwind Play CDN (v3). Pages load one
  ~50 KB cached CSS file instead of a ~400 KB script, render without a flash
  of unstyled content, and work with no outside CDN except Google Fonts.
  `cdn.tailwindcss.com` is gone from the Content-Security-Policy. The built
  file is committed, so deployments still need no Node. Checked page by page
  against 1.0.0 (every workspace, admin and portal page plus their dialogs,
  light and dark): identical, except that fields without an explicit
  background now use the theme's surface colour in dark mode instead of the
  browser's grey, and file pickers get the flat bordered button their
  classes always asked for.
  Needs Safari 16.4+, Chrome 111+ or Firefox 128+.

### Fixed

- **Docker quick start redirected to a dead https:// page.** It ran in
  production mode on `http://localhost:8080`, and production mode forced
  HTTPS. HTTPS is now enforced when the site address is `https://`, and the
  Secure cookie flag follows the same rule, so a plain-http local demo works.
- **Redirect loop behind a TLS-terminating proxy.** `app.proxyIPs` set in
  `.env` (and Docker's `APP_PROXY_IPS`) was silently ignored, because
  CodeIgniter only fills array settings key by key. It's now parsed as a
  comma-separated list, e.g. `app.proxyIPs = 10.0.0.5/32`.
- **Docker ignored changes to its settings after the first boot.** The
  environment, address, proxies and database settings are now re-applied
  on every start. The encryption key and any keys you added by hand are kept.
- **The Docker image did not actually work.** CI only ever built it; the new
  stack test runs it, and that turned up three bugs:
  - **Missing libraries:** the build removed the runtime libraries of the
    intl, gd, ldap and zip extensions, so every request failed with
    `Class "Locale" not found`. The build now keeps them, and fails if an
    extension can't load.
  - **Settings never reached the web server:** the base image's world-writable
    document root made the kernel's symlink protection hide the generated
    `.env` from Apache. Web requests ran without an address, database settings
    or encryption key. The document root is now root-owned and not writable
    by the PHP user, which the image already intended.
  - **`cron` always reported unhealthy:** it inherited the web healthcheck. It
    now checks that the scheduler loop is still running.
- **Links carried `/index.php/`.** `app.indexPage` defaulted to `index.php`,
  so on every install whose `.env` didn't override it, emailed links and SSO
  callbacks looked like `https://host/index.php/auth/…`. Every supported
  setup rewrites clean URLs, so it now defaults to empty.

### Security

- **CodeIgniter upgraded from 4.7.4 to 4.7.6.** That covers ten framework
  advisories, including a SQL injection through named bind placeholders in
  the Query Builder and `$db->query()` (GHSA-25rf-99hr-7pmr). TicketHub does
  not use the affected upload validation, Parser or `sanitize_filename`
  paths, but the Query Builder is used everywhere. The new
  `View::$restrictParserConditionals` hardening option is turned on.
- **An API token could become a full browser session.** When an API call
  failed with a server error, the response carried a cookie for a real,
  signed-in session: the token's user, with no two-factor prompt. API
  requests now use a request-only session that is never stored and never
  sent as a cookie. Any stored session still carrying an API marker is
  rejected, which also logs out sessions created this way before the fix.

## [1.0.0] - 2026-09-22

Not tagged or published on its own; ships as part of 1.1.0. TicketHub is a self-hosted IT service desk built on
CodeIgniter 4 and MySQL/MariaDB: one PHP application, no build step, no
queue workers.

### Added

- **Tickets** — incidents and service requests with codes (`INC-`, `SR-`),
  statuses, priorities, categories, tags, tasks, watchers, links, merges,
  bulk actions, saved views, time tracking, custom fields and CSV export.
- **Routing and teams** — groups, routing rules, a default team, claim and
  escalate flows, approvals for service requests.
- **SLA with business hours** — per-priority response/resolution targets,
  business-hours calendars with holidays, SLA pause on *Pending*, warnings
  and breach tracking, reopen counting.
- **Problems and changes** — problem records with root cause and workaround,
  KB linkage; change requests with risk, windows, approvals and state flow
  (including *Cancelled*); tickets link to both.
- **Assets** — inventory with assignment, ticket linkage, CSV import and a
  PDQ Connect sync.
- **Service catalog and knowledge base** — catalog items with dynamic forms
  and approvals; articles with categories, tags, votes and suggestions while
  typing a ticket.
- **Automations** — condition/action rules run on events and on a schedule
  (auto-close, nudges, escalation), with a run log.
- **Email in and out** — SMTP with editable notification templates,
  Microsoft 365 mailbox polling via Graph, a generic inbound-email webhook,
  threading by message id, reopen-on-reply rules, daily digest.
- **Self-service portal** — raise and follow tickets, reply, rate resolved
  tickets, browse the catalog and KB, announcements with expiry.
- **Reports and dashboard** — workload, SLA attainment, CSAT, exports.
- **Authentication and hardening** — bcrypt passwords with rules, forced
  password change, login throttling, remember-me with server-side expiry,
  session epoch (password change signs out other browsers), audit log,
  CSRF everywhere except the API, secure headers, production toggles for
  HTTPS/HSTS/Secure cookies.
- **Single sign-on** — Microsoft Entra ID with group-to-role mapping;
  generic OIDC and LDAP/Active Directory sign-in.
- **Two-factor authentication** — TOTP with recovery codes.
- **JSON API** — bearer tokens bound to a user (their role and scope apply),
  expiry, revocation, rate limiting; tickets list/show/create/reply and
  further resources.
- **Outbound webhooks** — signed event deliveries with retries and a
  delivery log (`tickethub:webhooks`).
- **Organizations** — label requesters with an organization (by hand or by
  email domain) and filter the ticket list by it.
- **Canned responses, Markdown and ticket templates** — reusable replies,
  Markdown-formatted messages, recurring and templated tickets.
- **Data retention** — scheduled purge of closed tickets, audit rows and
  delivery logs (`tickethub:retention`).
- **Internationalisation and dark mode** — translatable UI (English and
  French); the language choice lasts for the browser session, and the theme
  is remembered per browser.
- **Notifications** — in-app notification centre with per-user preferences.
- **Operations** — `tickethub:setup` for the first administrator, production
  `.env` template, cron scheduler (`tickets:cron`), Docker image and Compose
  stack (app, MariaDB, scheduler), GitHub Actions CI, PHPUnit feature suite.

### Security

- Demo seeder refuses to run in production and forces a password change for
  every seeded account.
- API responses never carry a session cookie; tokens are stored hashed.

[Unreleased]: https://github.com/daemonlabsapp/tickethub/compare/v1.2.2...HEAD
[1.2.2]: https://github.com/daemonlabsapp/tickethub/compare/v1.2.1...v1.2.2
[1.2.1]: https://github.com/daemonlabsapp/tickethub/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/daemonlabsapp/tickethub/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/daemonlabsapp/tickethub/releases/tag/v1.1.0
