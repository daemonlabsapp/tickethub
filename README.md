# TicketHub

[![CI](https://github.com/daemonlabsapp/tickethub/actions/workflows/ci.yml/badge.svg)](https://github.com/daemonlabsapp/tickethub/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP 8.3+](https://img.shields.io/badge/php-8.3%2B-777bb4.svg)](composer.json)
[![CodeIgniter 4](https://img.shields.io/badge/CodeIgniter-4.7-ef4223.svg)](https://codeigniter.com)

**A self-hosted IT service desk: tickets with SLAs, a self-service portal, and
problems, changes and assets, in one PHP app you run yourself.** Built and
maintained by [Daemon Labs](https://www.daemonlabs.app/).

[Live demo](https://th-demo.daemonlabs.app/) ·
[Website](https://tickethub.daemonlabs.app/) ·
[Guide](https://tickethub.daemonlabs.app/intro.html) ·
[Install with Docker](#quick-start-with-docker) ·
[Tour](https://tickethub.daemonlabs.app/#tour) ·
[Changelog](CHANGELOG.md)

![The TicketHub agent dashboard: KPI tiles, the queue with SLA timers and the breach horizon](docs/screenshots/dashboard.webp)

- **ITSM without a per-agent bill.** Incidents and requests with SLAs on
  business-hours calendars, problems, changes with approvals, assets, a
  knowledge base and a service catalog. All of it is MIT-licensed; there is
  no paid edition.
- **Fits a Microsoft 365 desk or any other.** Sign in with Entra ID, OIDC,
  SAML or LDAP. Mail in from Microsoft 365 or any IMAP mailbox, mail out by
  SMTP or Microsoft Graph.
- **Small to run.** One CodeIgniter 4 app on MySQL or MariaDB with a file
  cache and cron: no Elasticsearch, Redis or queue workers, and no Composer
  at runtime. Docker images for amd64 and arm64 bring their own HTTPS.

**Try it without installing anything:** the
[live demo](https://th-demo.daemonlabs.app/) signs you in with one click as
an agent, a requester or an administrator. You can raise and work tickets
there; settings can't be saved, and everything resets at the top of every
hour.

The [website](https://tickethub.daemonlabs.app/) has a tour of the
features and a guide to installing and running TicketHub and using it as an
administrator, an agent or a requester, plus the API. Its source is plain
HTML in [`docs/`](docs/index.html) (see
[Publishing the guide](#publishing-the-guide)).

## Screenshots

| Agent dashboard | Ticket view |
| --- | --- |
| ![Dashboard](docs/screenshots/dashboard.webp) | ![Ticket](docs/screenshots/ticket.webp) |

| Self-service portal | Admin — Automations |
| --- | --- |
| ![Portal](docs/screenshots/portal.webp) | ![Admin](docs/screenshots/admin-rules.webp) |

<details>
<summary>Same four screens in dark mode</summary>

| Agent dashboard | Ticket view |
| --- | --- |
| ![Dashboard, dark mode](docs/screenshots/dashboard-dark.webp) | ![Ticket, dark mode](docs/screenshots/ticket-dark.webp) |

| Self-service portal | Admin — Automations |
| --- | --- |
| ![Portal, dark mode](docs/screenshots/portal-dark.webp) | ![Admin, dark mode](docs/screenshots/admin-rules-dark.webp) |

</details>

More screens (the queue, changes, assets, reports, the service catalog, the
Ctrl+K palette and the portal on a phone) are on the
[website](https://tickethub.daemonlabs.app/#tour) and throughout the guide.

## Features

- **Tickets** — incidents and service requests, priorities, admin-managed
  categories, tags, tasks, watchers, linked tickets, merges, bulk actions,
  saved views, time tracking, custom fields, CSV export, full audit trail,
  and a warning when another agent is on the same ticket.
- **SLA with business hours** — per-priority response and resolution targets,
  calendars with holidays, pause while *Pending*, warnings before breach.
- **Routing and teams** — groups, routing rules, default team, claim/escalate,
  approvals for service requests.
- **Problems, changes, assets** — root-cause records, change requests with
  risk/window/approvals, an asset inventory with PDQ Connect import.
- **Service catalog and knowledge base** — catalog items with dynamic forms,
  articles with votes and suggestions while a requester types.
- **Automations** — event- and time-based rules: auto-close, nudges,
  escalation, notifications.
- **Email** — notifications over SMTP or Microsoft 365 (Graph) with editable
  templates, mailbox polling
  over IMAP (Gmail, Fastmail, your own server) or Microsoft 365 (Graph), an
  inbound JSON webhook (provider webhooks need a small relay), threading,
  daily digest.
- **Portal** — raise and follow tickets, reply, rate, browse KB and catalog,
  announcements, and optionally see your organization's tickets.
- **Identity** — local accounts with strong-password rules, Microsoft Entra ID,
  generic OIDC, LDAP/Active Directory, TOTP two-factor with recovery codes.
- **Integration** — bearer-token JSON API scoped to a user, signed outbound
  webhooks with retries, organizations to group people (email-domain
  auto-assign, ticket-list filter, optional ticket sharing between members;
  not a tenant boundary for agents), CSV import of people.
- **Agent comfort** — canned responses, Markdown, ticket templates and
  recurring tickets, notification centre, dark mode, your own name, logo and
  colour, reports over any period, translatable UI (English and French for
  the portal and ticket screens).
- **Operations** — data retention, `tickethub:setup`, production `.env`
  template, Docker image and Compose stack, CI, PHPUnit feature suite.

## Quick start with Docker

TicketHub runs from two files: [`docker/compose.yaml`](docker/compose.yaml)
and a `.env` next to it, which you create from
[`docker/.env.example`](docker/.env.example). The images are published to the
GitHub Container Registry for amd64 and arm64, so nothing needs building.

```bash
mkdir tickethub && cd tickethub
curl -fsSLO https://raw.githubusercontent.com/daemonlabsapp/tickethub/main/docker/compose.yaml
curl -fsSL  https://raw.githubusercontent.com/daemonlabsapp/tickethub/main/docker/.env.example -o .env
nano .env                       # set DB_PASSWORD and TICKETHUB_DOMAIN
docker compose up -d
docker compose exec app php spark tickethub:setup --email you@company.com --name "Your Name"
```

The last command prints a one-time password for the first Administrator.
Sign in at `https://<your domain>/login`, or at http://localhost/login if you
left `TICKETHUB_DOMAIN` empty for a local try-out, and choose your own password.

**Dockge, Portainer or a TrueNAS custom app:** create a stack and paste
`compose.yaml` as its compose file and `.env.example` as its `.env`. Edit the
`.env`, deploy, then run the `tickethub:setup` line in the **app** container's
terminal. Dockge's **Update** button pulls new releases.

**HTTPS comes with it.** Set `TICKETHUB_DOMAIN=helpdesk.example.com` and pick
where the certificate comes from with `TICKETHUB_TLS`:

| `TICKETHUB_TLS` | For |
|---|---|
| `auto` | Public sites: a free Let's Encrypt certificate, renewed automatically |
| `dns` | Internal sites on a public domain: Let's Encrypt via Cloudflare, Azure DNS or Route 53 |
| `files` | Your own certificate, e.g. from your company CA, in `certs/` next to `compose.yaml` |
| `internal` | Anything else: TicketHub's own authority; install its root on client PCs once |
| `upstream` | A load balancer or tunnel in front already does HTTPS |

Are ports 80 and 443 already taken, for example by a NAS's own web interface?
Give the host an extra IP address and set
`TICKETHUB_HTTPS_BIND=192.168.1.51:443` and `TICKETHUB_HTTP_BIND=192.168.1.51:80`.
You can also use another port, e.g. `8443`.

Change `.env` any time and run `docker compose up -d` again to apply it.
**Admin → Address & HTTPS** shows whether the address, HTTPS and certificate
are right, and how to fix them if not. The full guide is
[docs/https.md](docs/https.md).

**Updating:** back up first ([docs/backup.md](docs/backup.md#docker): the
database, attachments and encryption key), then
`docker compose pull && docker compose up -d`. Migrations run automatically
on start and can't be undone without that backup. `.env.example` pins
`TICKETHUB_VERSION` to one release line (`1.2`), so a pull brings that line's
fixes only; change it to move to the next release, or set `edge` to follow
`main` (testing only).

What's running:
- `caddy` on ports 80 and 443: HTTPS and certificates.
- `app`: Apache + PHP 8.4, with `public/` as the document root.
- `db`: MariaDB 11.8 (the LTS line; patch releases arrive with `docker compose pull`).
- `cron`: the same image as `app`, looping over the [scheduled commands](#cron-jobs).

Data lives in named volumes: `db_data` (the database), `app_writable`
(attachments, sessions, logs), `app_config` (the generated settings,
including the encryption key) and `caddy_data` (certificates). See
[docs/backup.md](docs/backup.md) for what to back up. To build the
images yourself from a clone:
`cd docker && docker compose -f compose.yaml -f compose.build.yaml up -d --build`.

## Manual install

Requirements: PHP 8.3+ with `intl`, `mbstring`, `mysqli`, `curl`, `openssl`,
`json` (plus `gd` for image thumbnails and `ldap` for directory sign-in);
MySQL 8.0+ or MariaDB 10.6+; Apache with `mod_rewrite`, nginx or Caddy with
the document root at `public/`; cron. The framework itself lives in `system/`
and needs no Composer step, but SAML sign-in is a real package — run
`composer install --no-dev` once to enable it (the Docker image already
does). Everything else works without ever running Composer.

Supported browsers: current Chrome, Edge and Firefox (128+), and Safari 16.4+.

```bash
git clone https://github.com/daemonlabsapp/tickethub.git tickethub && cd tickethub
composer install --no-dev           # optional — only needed for SAML sign-in
cp env.production.example .env      # then edit: database.default.*
php spark key:generate              # writes encryption.key into .env
php spark migrate --all             # creates the schema (no demo data)
php spark tickethub:setup --email you@company.com --name "Your Name" --url https://helpdesk.example.com/
```

`tickethub:setup` creates the first Administrator and prints a one-time
password; you choose your own at first sign-in. It refuses to run when an
Administrator already exists unless you pass `--force`. `--url` sets the site
address. Change it later with `php spark tickethub:url <address>`. For HTTPS,
put Caddy, nginx or Apache in front; [docs/https.md](docs/https.md) has
copy-paste configs, including for a reverse proxy or load balancer.

For a local demo, keep `CI_ENVIRONMENT = development` (copy `env` instead of
the production template) and run `php spark db:seed TicketHubSeeder` — this
loads fictional teams, people and tickets. Every seeded account signs in with
the password `password` and is forced to change it. The seeder refuses to run
in production unless `TICKETHUB_ALLOW_DEMO_SEED=1` is set. To try it without
a web server: `php spark serve` and open http://localhost:8080.

## Production checklist

Copy `env.production.example` to `.env` and fill in the values. In short:

1. **`CI_ENVIRONMENT = production`**: turns off the debug toolbar and
   detailed error pages, hides the demo-login block, and blocks the demo
   seeder. With an `https://` address it also enforces HTTPS: http requests
   are redirected, HSTS is sent, and cookies are marked `Secure`.
2. **Site address**: `php spark tickethub:url https://helpdesk.example.com/`.
   Behind a separate proxy or load balancer, add `--trust-proxy=<its IP>`,
   or you'll get a redirect loop. Then check **Admin → Address & HTTPS**.
3. **`encryption.key`** — run `php spark key:generate`. Without it, SMTP /
   Entra / PDQ / webhook secrets are stored in plaintext and the Admin page
   shows a warning.
4. **Database** — `database.default.*` in `.env`; the DB user needs DDL rights
   for migrations.
5. **Web server document root = `public/`**. Never expose the project root.
   `public/.htaccess` handles rewrites on Apache; for nginx use
   `try_files $uri $uri/ /index.php?$args;`.
6. **`writable/` must be writable** by the PHP user (sessions, cache, logs,
   uploaded attachments live there):
   `chown -R www-data:www-data writable && chmod -R ug+rwX writable`.
7. **Cron** — see [Cron jobs](#cron-jobs). Every 5 minutes is plenty for the
   ticket scheduler.
8. **First admin** — `php spark tickethub:setup --email ...` (see Install).
9. **Email** — Admin → Email settings (SMTP host, port, credentials, from
   address). Needed for invites, password resets and notifications. Send a
   test from the same page.
10. **Mailbox → tickets** (optional) — Admin → Email settings. Either
    *IMAP mailbox* (server, username and password; see
    [Inbound email](#inbound-email)) or *Microsoft 365 mailbox*, which uses
    the Entra app registration below with the application permission
    `Mail.ReadWrite`. Both are polled by the cron job.
11. **Single sign-on** (optional) — Admin → Single sign-on. Register a Web app
    in Entra ID with redirect URI `https://<host>/auth/azure/callback`, paste
    tenant id (a GUID; `common`/`organizations` are accepted but let any work
    account sign in), client id and client secret. For automatic role
    mapping, add the **groups claim** to the ID token in the app's *Token
    configuration* and paste the object ids of your agent and administrator
    groups.
12. **Inbound email webhook** (optional) — Admin → Email settings →
    *Inbound email → tickets*. Something you run POSTs TicketHub's JSON
    format to `/api/inbound-email` with the `X-Inbound-Secret` header shown
    there; a mail provider's own inbound webhook needs a small relay (see
    [Inbound email](#inbound-email)).
13. **Backups** — the database, `writable/uploads/`, and the
    `encryption.key`, kept apart from the database dump. A restore without
    that key loses every stored secret and locks out everyone with 2FA. See
    [docs/backup.md](docs/backup.md).

Sessions expire after 8 hours of inactivity. Changing or resetting a password
signs out every other browser for that account.

## Configuration

Everything an administrator changes lives in the Admin area (`/app/admin`) and
is stored in the database; secrets are encrypted at rest when `encryption.key`
is set. Environment-level settings (URL, database, environment) live in
`.env` — see `env.production.example` for every supported key.

### SMTP and notifications

Admin → **Email settings**: host, port, encryption, credentials, from
address, and a test-send button. Notification templates (new ticket, reply,
status change, SLA warning, …) are editable under Admin → **Email templates**, and
each user can tune what they receive under their account preferences. When
SMTP is not configured, mail is skipped and logged rather than failing.

**Microsoft 365 instead of SMTP.** Under Admin → Email settings → Outgoing
email, choose *Microsoft 365 (Graph API)*. It uses the app registration from
Admin → Single sign-on. Grant it the **Application** permission `Mail.Send`
with admin consent, and set the From address to a mailbox in your tenant.
Limit the app to that mailbox with an Exchange application access policy or
RBAC for Applications. HTML mail sent this way has no plain-text part.

### Inbound email

Three ways to turn mail into tickets and replies:

- **IMAP mailbox** — Admin → Email settings → *IMAP mailbox*. Works with any
  IMAP server: Gmail (`imap.gmail.com`, port 993, an
  [app password](https://support.google.com/accounts/answer/185833)),
  Fastmail, Dovecot and so on. `tickets:cron` reads unread mail in the folder
  (default `INBOX`) and marks it read once it is filed; nothing is deleted.
  Connections use SSL/TLS or STARTTLS and check the server's certificate; an
  unencrypted connection is allowed only to a server on the same machine.
  Messages over 25 MB are left unread. Microsoft 365 no longer accepts
  passwords over IMAP, so use the Microsoft 365 option for it.

  **Trusted mail server.** Mail claiming to come from an agent is filed only
  when the receiving server vouches for the sender, and anyone can write an
  `Authentication-Results` header into the mail they send. So TicketHub reads
  only the topmost one stamped with the name you enter here: the first word
  of that header in mail your mailbox receives (`mx.google.com` for Gmail).
  Leave it blank and mail from staff addresses is not filed; requesters are
  unaffected.
- **Microsoft 365 mailbox** — Admin → Email settings → *Microsoft 365
  mailbox*. Uses the Entra app registration with application permission
  `Mail.ReadWrite`; `tickets:cron` polls it. Replies are threaded by
  message id; a reply to a closed ticket reopens it within the configurable
  window or creates a new one.
- **Generic webhook** — `POST /api/inbound-email` with the
  `X-Inbound-Secret` header and `Content-Type: application/json`. It accepts
  only TicketHub's own JSON format, not any provider's native payload:

  ```json
  {
    "from": "Name <user@example.com>",
    "subject": "Printer jammed",
    "text": "Plain-text body",
    "from_name": "optional",
    "message_id": "<optional@id>",
    "in_reply_to": "<optional@id>",
    "references": "<optional@id> <...>",
    "to": ["desk@example.com", "Name <colleague@example.com>"],
    "cc": ["manager@example.com"],
    "headers": { "Authentication-Results": "...", "Auto-Submitted": "..." },
    "attachments": [{ "name": "log.txt", "content": "<base64>" }]
  }
  ```

  `from` and `subject` or `text` are required; the rest is optional. An
  INC-/SR- code in the subject (or a known message id) appends a reply.
  When the mail opens a new ticket, `to` and `cc` become its Cc list (see
  *Cc on tickets* below); they are ignored on replies.
  `headers` feeds the auto-reply guard (`Auto-Submitted`, `Precedence`,
  `X-Auto-Response-Suppress`) and the staff check. A header can be a string,
  or a list of strings, topmost first, when it appears more than once. Mail
  claiming to come from an agent is filed only when the topmost
  `Authentication-Results` stamped by the *Trusted mail server* named in the
  webhook's settings shows a DMARC or aligned DKIM pass, so pass every
  `Authentication-Results` header, in order; left blank, mail from staff
  addresses is not filed. Mailgun routes, SendGrid Inbound Parse and Postmark
  inbound post their own formats (mostly `multipart/form-data`, which gets a
  `415`), so put a small relay — a serverless function or script — in
  between that maps their fields onto this JSON. Unknown senders are handled
  by the policy you pick (create a requester account / drop the message).

### SSO / SAML / OIDC / LDAP and 2FA

<!-- SECTION: identity -->
**Two-factor authentication.** Any user can enrol an authenticator app (Google or Microsoft Authenticator, Authy, 1Password) at Account → Security: scan the QR code, confirm a code, and save the ten one-time recovery codes. Admin → Identity & 2FA sets the policy (optional, required for agents, or required for everyone); users in scope are held on the Security page until enrolled, and can't open attachments until then. API tokens are not covered: an administrator issues each one, and it works without 2FA. Administrators can reset a user's 2FA there. Secrets are encrypted at rest when `encryption.key` is set.

**Single sign-on (Microsoft Entra ID).** Admin → Single sign-on: tenant, client ID and secret; redirect URI `<base>/auth/azure/callback`. Optional Entra group IDs map members to Agent or Administrator.

**Single sign-on (OpenID Connect / Google).** Admin → Identity & 2FA → OpenID Connect: click *Google Workspace* (issuer `https://accounts.google.com`) or enter any issuer with a discovery document (Okta, Keycloak, Auth0, Authentik); add redirect URI `<base>/auth/oidc/callback` at the provider; paste client ID and secret. Existing accounts match by email; new people are created as Requesters. Optional role mapping: claim and value for Agent and Administrator (for example `groups` contains `it-admins`). Supervisors and the last Administrator are never demoted.

**Single sign-on (SAML 2.0).** Admin → Identity & 2FA → SAML: paste the identity provider's metadata URL and TicketHub imports the entity ID, SSO URL and signing certificate (fetched over HTTPS with certificate validation), or fill those three fields in by hand. Give the provider our metadata at `<base>/auth/saml/metadata`, or its ACS URL and entity ID directly. Every assertion must be signed — an unsigned or tampered response is rejected regardless of any other setting — and signature verification is done by the widely used `onelogin/php-saml` toolkit rather than by hand. The email comes from the NameID (emailAddress format) unless you map a specific attribute; optional role mapping works the same way as OIDC. Requires `composer install` (bundled in the Docker image already); the tab says so and disables itself if the package is missing.

**LDAP / Active Directory.** Requires the php-ldap extension. Configure host, port, encryption, a read-only bind account, base DN and user filter (`{login}` is what was typed). On sign-in, unknown emails and directory-linked accounts are verified against the directory, profile attributes are synced, and `memberOf` can map roles. Local accounts keep local passwords; 2FA still applies. When an existing local account first signs in through the directory, its old local password is removed, so it can't come back into use if LDAP is turned off later. A local Administrator is never linked to a directory or SSO identity that has the same email; it stays the break-glass account and signs in with its password.

**Notification preferences.** Account → Notifications: per-event email and in-app checkboxes, plus "Daily digest instead of instant email". The digest is sent by `php spark tickethub:digest` (schedule daily; `--dry-run` previews).
<!-- /SECTION: identity -->

### Cc on tickets

A ticket can copy up to 10 email addresses. When an email opens a ticket
(IMAP, Microsoft 365 or the webhook), the other people on its To and Cc lines
are copied, except the desk's own addresses, staff (add them as watchers),
the sender and invalid addresses; auto-replies add no one. Agents add and
remove addresses in the ticket sidebar, and the "Send" button shows how
many people a public reply will be copied to. Copied people get the
requester's emails on their Cc line and can reply by email like a watcher,
but they never see private notes, never get the rating links (the
resolution email goes to the requester only) and have no portal access.
The requester sees the list in the portal, read-only. The API returns `cc`
on tickets and accepts it on `POST` and `PATCH` (agents only).

### Replies, Markdown and templates

<!-- SECTION: replies -->
**Canned responses.** Admin → Canned responses holds global and per-group responses with an optional `/shortcut`. Agents insert them from the reply box ("Insert response", searchable) or by typing `/shortcut` at the start of a line and pressing Tab. Placeholders `{{requester_first_name}}`, `{{requester_name}}`, `{{agent_name}}`, `{{ticket_code}}` and `{{ticket_subject}}` are filled in. "Save as response" keeps a personal one.

**Markdown replies.** Agent and portal reply boxes accept Markdown (headings, bold, italic, code, links, lists, quotes) with a toolbar and a Preview tab. Paste or drop an image to attach it inline. Older messages render unchanged. Email copies of Markdown replies are sent as HTML with a plain-text alternative.

**Ticket templates and recurring tickets.** Admin → Ticket templates defines pre-filled tickets with a task list. "Start from template" sits at the top of New ticket, and supervisors can save any ticket as a template. A recurring schedule (daily, weekly or monthly, in a chosen timezone) raises a ticket from a template; this needs `php spark tickets:cron`.

**CSAT by email.** The resolution email includes five one-tap rating links that need no sign-in. Ratings are single-use, and a comment can be added once within 7 days.

**Reply by email.** Replying to a ticket notification adds the reply to that ticket, for requesters and agents alike. The quoted conversation below the reply is cut off, since the ticket already shows it. A forward (a `Fwd:`/`FW:` subject or a forwarded-message divider) is kept whole. Agents can start the message with `#note` to file it as a private note instead.
<!-- /SECTION: replies -->

### Webhooks, organizations and the API

<!-- SECTION: platform -->
**Organizations.** Admin → Organizations: name, email domain, notes. "Auto-assign by email domain" attaches every person with a matching email who has no organization yet. The People dialog has an Organization select, and the ticket list can filter by organization. "Members can see each other's tickets" (off by default) lets everyone in the organization view and answer each other's tickets in the portal, by email and with requester API tokens; internal notes stay hidden, only the person who raised a ticket can rate or reopen it, and they are emailed when a colleague replies. Turning it off removes the access at once.

**Importing people.** Admin → People & access → Import people takes a CSV file (UTF-8, comma or semicolon, up to 2 MB and 5,000 rows) with an `email` column and optional `name`, `role`, `organization`, `phone`, `title`, `department` and `site`; a template is on the page. Roles are Requester (the default), Agent or Supervisor; administrators are still added one at a time. A preview shows what each row will do before anything is saved. Existing people are skipped unless "Update existing people" is ticked, and an import never changes a role or password. New people must choose a password at first sign-in: tick "Email each new person a one-time password", or let them use "Forgot password" or single sign-on.

**Webhooks.** Admin → Webhooks: URL, signing secret (shown once) and an event list. Payload is JSON `{event, occurred_at, data}` with headers `X-TicketHub-Event`, `X-TicketHub-Delivery` and `X-TicketHub-Signature: sha256=HMAC-SHA256(secret, raw body)`. Deliveries time out after 5 seconds and retry at 1m, 5m, 30m, 2h and 12h via `php spark tickethub:webhooks`; an endpoint is disabled after 20 consecutive failures. The delivery log has Retry and Send test.

**REST API.** Bearer tokens from Admin → Integrations act as a chosen user, can expire, and are rate limited to 120 requests per minute. Resources: `me`, `tickets` (list, create, show, PATCH, reply, messages), `users`, `organizations`, `kb/articles`, `assets`, `changes` (with approve and reject), `problems`. Lists return `{data, page, per_page, total}`; errors return `{error}`. Interactive docs at `/api/docs`, the OpenAPI 3 spec at `/api/openapi.json`, and curl examples in [docs/api/README.md](docs/api/README.md).

**Data lifecycle.** People → Edit → "Export data (JSON)" or "Anonymize". Admin → Data retention sets how long Closed tickets, audit rows, webhook deliveries and read notifications are kept (0 keeps forever), whether attachments are purged with tickets, and previews the counts. `php spark tickethub:retention` applies it (daily; `--dry-run` previews). Orphaned uploads older than 7 days are always swept.
<!-- /SECTION: platform -->

The core of the API, for reference. Create a token under Admin →
**Integrations → API tokens**. Each token acts as one chosen
agent/supervisor/administrator (their role and team scope apply, and the
audit log names them), can be given an expiry in days, and is limited to
120 requests per minute. Tokens are shown once and stored hashed.

```
Authorization: Bearer <token>
Content-Type: application/json

GET  /api/tickets?status=Open&open=1&page=1&per_page=25
GET  /api/tickets/INC-2101
POST /api/tickets          {"subject": "...", "body": "...", "requester_id": 7,
                            "priority": "High", "type": "Incident",
                            "category": "Network", "group_id": 2}
POST /api/tickets/INC-2101/reply   {"body": "...", "kind": "reply" | "note"}
```

Responses are JSON. Errors are `{"error": "..."}` with 400 (bad JSON),
401/403 (auth), 404, 422 (validation) or 429 (rate limit). API calls never
receive a session cookie.

### Appearance and languages

<!-- SECTION: ux -->
**Dark mode.** TicketHub follows your operating system's colour scheme automatically. Use the sun/moon button in the header (or Appearance in the account menu) to force Light or Dark; the choice is remembered per browser. Native controls, error pages and the SLA burn bar all follow the theme.

**Branding.** Admin → Platform & security → Branding sets the service name, subtitle, sign-in headline and tagline, a logo and favicon (PNG, JPEG or WebP up to 512 KB, re-encoded on upload; SVG is refused because it can carry script) and a brand colour. The colour restyles both themes and notification emails, button text is picked for contrast, and colours too light to read are refused. Footers keep "Powered by TicketHub" with the version. Uploaded images live in `writable/uploads/branding`: include it in backups.

**Categories.** Admin → Ticket setup → Categories adds, renames, reorders and deactivates categories and picks the default. Renaming one updates existing tickets, templates, routing rules and automation conditions. Types and statuses are fixed, because ticket numbers, approvals, the SLA clock and automations depend on them.

**Reports.** Reports cover the last 7, 30 or 90 days, 6 or 12 months, or a custom From–To period of up to 3 years (`?range=custom&from=YYYY-MM-DD&to=YYYY-MM-DD`), read in the display timezone with both days included. Every figure, the raised-and-resolved chart (daily, weekly or monthly depending on the period) and the CSV export use the same window.

**Working on the same ticket.** The ticket page shows when another agent is viewing it or writing a reply; it asks the server every 20 seconds while the tab is visible, and nothing is stored in the database. When you send a public reply, it is checked against the newest message and the status you saw. If something changed, the reply isn't sent and your text is put back so you can read the update first.

**Languages.** The whole interface ships in English and French: the portal, sign-in pages, every agent screen and the Admin area. Each person picks Automatic, English or Français in the account menu, and the choice is saved to their account; the EN/FR links in the portal footer work too. TicketHub uses, in order: a language just picked, the one chosen earlier in this browser session, the one saved to the account, the browser's language when TicketHub has it, then the site default (Admin → Business hours → Default language). Notification emails and the notes TicketHub writes on tickets stay in the site's default language. Adding a language is a copy of `app/Language/en/`; see [docs/i18n.md](docs/i18n.md).
<!-- /SECTION: ux -->

## Cron jobs

TicketHub has no queue workers; a handful of `spark` commands do the
background work. With Docker the `cron` service runs them for you
(`docker/cron.sh`). On a manual install add them to crontab (or the Windows
Task Scheduler) for the PHP user:

| Command | Schedule | What it does |
| --- | --- | --- |
| `php spark tickets:cron` | every 5 minutes | SLA warnings and breaches, time-based automations (auto-close, nudges, escalation), IMAP and Microsoft 365 mailbox polls, PDQ auto-sync. Takes a lock, so overlapping runs are harmless. |
| `php spark tickethub:webhooks` | every 5 minutes | Retries failed outbound webhook deliveries that are due. |
| `php spark tickethub:digest` | daily (e.g. 07:00) | Emails each user who opted in a summary of their open work. |
| `php spark tickethub:retention` | daily (off-hours) | Purges closed tickets, audit rows, webhook deliveries and read notifications older than the retention settings (Admin → Data retention), deletes daily logs (`writable/logs/log-*.log`) older than 30 days (`--log-days=N` to change, `0` keeps them), and moves `cron.log` to `cron.log.1` once it passes 5 MB. |

```cron
*/5 * * * * cd /var/www/tickethub && php spark tickets:cron        >> writable/logs/cron.log 2>&1
*/5 * * * * cd /var/www/tickethub && php spark tickethub:webhooks  >> writable/logs/cron.log 2>&1
0 7 * * *   cd /var/www/tickethub && php spark tickethub:digest    >> writable/logs/cron.log 2>&1
30 3 * * *  cd /var/www/tickethub && php spark tickethub:retention >> writable/logs/cron.log 2>&1
```

Every command exits non-zero when it fails, so cron mail or a monitor can
see it.

Other useful commands: `php spark tickethub:setup` (first administrator),
`php spark pdq:test` (check the PDQ Connect key), `php spark migrate --all`,
`php spark routes`.

## Upgrading

Back up first ([docs/backup.md](docs/backup.md); with Docker, before
`docker compose pull`, because the new image migrates the database as soon as
it starts). Then pull the release, run `php spark migrate --all` and
`php spark cache:clear` (Docker does both on start). Release-specific notes
and the full procedure are in
[docs/UPGRADING.md](docs/UPGRADING.md); every change is listed in
[CHANGELOG.md](CHANGELOG.md).

## Roadmap

- Mobile PWA for agents (offline-tolerant queue, push notifications)
- Additional languages beyond English and French — see
  [docs/i18n.md](docs/i18n.md) to contribute one
- Scheduled reports by email
- Asset discovery beyond PDQ Connect (Intune, Jamf)

Have something else in mind? Open a
[feature request](.github/ISSUE_TEMPLATE/feature_request.md).

## Development

```bash
composer install                                   # PHPUnit, php-cs-fixer
cp env .env && php spark key:generate
php spark migrate --all && php spark db:seed TicketHubSeeder
php spark serve                                    # http://localhost:8080
composer test                                      # see tests/README.md for the test DB
composer cs                                        # coding style (dry run)
composer analyse                                   # static analysis (PHPStan)
```

### Publishing the guide

The website lives in `docs/`: `index.html` is the landing page, `intro.html`
and its sibling pages are the guide, and `docs/assets/` holds the shared
stylesheet, script and self-hosted fonts. It is static: no build step, no
external requests. The screenshots in `docs/screenshots/` are regenerated with
`capture.mjs` there (see its README). To publish it with GitHub Pages:
**Settings → Pages → Build and deployment → Source: Deploy from a branch**,
then pick the `main` branch and the `/docs` folder and save. GitHub serves it
at `https://<owner>.github.io/tickethub/` a minute later, and republishes on
every push to `main`. The empty `docs/.nojekyll` file tells Pages to serve
the files as they are. `docs/CNAME` puts the project's own site on
`tickethub.daemonlabs.app`; delete it in a fork. To preview locally, open `docs/index.html` in a
browser, or run `php -S localhost:8090 -t docs`.

## Contributing

Bug reports, feature requests and pull requests are welcome.
[CONTRIBUTING.md](CONTRIBUTING.md) covers the development setup, coding
style, how to add a migration, an admin tab or a module route file, and the
pull request process. Please follow the [Code of Conduct](CODE_OF_CONDUCT.md).

## Security

Found a vulnerability? Please **do not** open a public issue — see
[SECURITY.md](SECURITY.md) for how to report it privately, what is in scope
and our 90-day disclosure policy.

## License

The application code is released under the MIT license (see [`LICENSE`](LICENSE)).
The CodeIgniter 4 framework bundled in `system/` keeps its own MIT license,
© the CodeIgniter Foundation (see [`system/LICENSE`](system/LICENSE)).
