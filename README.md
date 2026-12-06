# TicketHub

[![CI](https://github.com/iamtherealtim/tickethub/actions/workflows/ci.yml/badge.svg)](https://github.com/iamtherealtim/tickethub/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP 8.3+](https://img.shields.io/badge/php-8.3%2B-777bb4.svg)](composer.json)
[![CodeIgniter 4](https://img.shields.io/badge/CodeIgniter-4.7-ef4223.svg)](https://codeigniter.com)

TicketHub is a self-hosted IT service desk for teams that want ITSM without
the enterprise price tag: tickets with real SLAs and business hours, problems,
changes and assets, a self-service portal with a knowledge base and service
catalog, automations, email in and out, single sign-on, two-factor
authentication, webhooks and a JSON API — in **one CodeIgniter 4 application
on MySQL/MariaDB**. No build step to deploy (the stylesheet ships prebuilt),
no queue workers, no Composer at runtime. Clone it, point a web server at
`public/`, run two `spark` commands.

## Screenshots

| Agent workspace | Ticket view |
| --- | --- |
| ![Dashboard](docs/screenshots/dashboard.png) | ![Ticket](docs/screenshots/ticket.png) |

| Self-service portal | Admin — SLA policies |
| --- | --- |
| ![Portal](docs/screenshots/portal.png) | ![Admin](docs/screenshots/admin-sla.png) |

<details>
<summary>Same four screens in dark mode</summary>

| Agent workspace | Ticket view |
| --- | --- |
| ![Dashboard, dark mode](docs/screenshots/dashboard-dark.png) | ![Ticket, dark mode](docs/screenshots/ticket-dark.png) |

| Self-service portal | Admin — SLA policies |
| --- | --- |
| ![Portal, dark mode](docs/screenshots/portal-dark.png) | ![Admin, dark mode](docs/screenshots/admin-sla-dark.png) |

</details>

## Features

- **Tickets** — incidents and service requests, priorities, categories, tags,
  tasks, watchers, linked tickets, merges, bulk actions, saved views, time
  tracking, custom fields, CSV export, full audit trail.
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
- **Email** — SMTP notifications with editable templates, mailbox polling
  over IMAP (Gmail, Fastmail, your own server) or Microsoft 365 (Graph), an
  inbound JSON webhook (provider webhooks need a small relay), threading,
  daily digest.
- **Portal** — raise and follow tickets, reply, rate, browse KB and catalog,
  announcements.
- **Identity** — local accounts with strong-password rules, Microsoft Entra ID,
  generic OIDC, LDAP/Active Directory, TOTP two-factor with recovery codes.
- **Integration** — bearer-token JSON API scoped to a user, signed outbound
  webhooks with retries, organizations to group people (label, email-domain
  auto-assign, ticket-list filter; not a tenant or access boundary).
- **Agent comfort** — canned responses, Markdown, ticket templates and
  recurring tickets, notification centre, dark mode, translatable UI
  (English and French for the portal and ticket screens).
- **Operations** — data retention, `tickethub:setup`, production `.env`
  template, Docker image and Compose stack, CI, PHPUnit feature suite.

## Quick start with Docker

TicketHub runs from two files: [`docker/compose.yaml`](docker/compose.yaml)
and a `.env` next to it, which you create from
[`docker/.env.example`](docker/.env.example). The images are published to the
GitHub Container Registry for amd64 and arm64, so nothing needs building.

```bash
mkdir tickethub && cd tickethub
curl -fsSLO https://raw.githubusercontent.com/iamtherealtim/tickethub/main/docker/compose.yaml
curl -fsSL  https://raw.githubusercontent.com/iamtherealtim/tickethub/main/docker/.env.example -o .env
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

**Updating:** `docker compose pull && docker compose up -d`. Migrations run
automatically. Set `TICKETHUB_VERSION=1.1` in `.env` to stay on one release
line, or `edge` to follow `main`.

What's running:
- `caddy` on ports 80 and 443: HTTPS and certificates.
- `app`: Apache + PHP 8.4, with `public/` as the document root.
- `db`: MariaDB 11.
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
git clone https://github.com/iamtherealtim/tickethub.git tickethub && cd tickethub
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
    "headers": { "Authentication-Results": "...", "Auto-Submitted": "..." },
    "attachments": [{ "name": "log.txt", "content": "<base64>" }]
  }
  ```

  `from` and `subject` or `text` are required; the rest is optional. An
  INC-/SR- code in the subject (or a known message id) appends a reply.
  `headers` feeds the auto-reply guard (`Auto-Submitted`, `Precedence`,
  `X-Auto-Response-Suppress`) and the staff check: mail claiming to come
  from an agent is dropped unless `Authentication-Results` shows a DMARC
  or aligned DKIM pass. Mailgun routes, SendGrid Inbound Parse and Postmark
  inbound post their own formats (mostly `multipart/form-data`, which gets a
  `415`), so put a small relay — a serverless function or script — in
  between that maps their fields onto this JSON. Unknown senders are handled
  by the policy you pick (create a requester account / drop the message).

### SSO / SAML / OIDC / LDAP and 2FA

<!-- SECTION: identity -->
**Two-factor authentication.** Any user can enrol an authenticator app (Google or Microsoft Authenticator, Authy, 1Password) at Account → Security: scan the QR code, confirm a code, and save the ten one-time recovery codes. Admin → Identity & 2FA sets the policy (optional, required for agents, or required for everyone); users in scope are held on the Security page until enrolled. Administrators can reset a user's 2FA there. Secrets are encrypted at rest when `encryption.key` is set.

**Single sign-on (Microsoft Entra ID).** Admin → Single sign-on: tenant, client ID and secret; redirect URI `<base>/auth/azure/callback`. Optional Entra group IDs map members to Agent or Administrator.

**Single sign-on (OpenID Connect / Google).** Admin → Identity & 2FA → OpenID Connect: click *Google Workspace* (issuer `https://accounts.google.com`) or enter any issuer with a discovery document (Okta, Keycloak, Auth0, Authentik); add redirect URI `<base>/auth/oidc/callback` at the provider; paste client ID and secret. Existing accounts match by email; new people are created as Requesters. Optional role mapping: claim and value for Agent and Administrator (for example `groups` contains `it-admins`). Supervisors and the last Administrator are never demoted.

**Single sign-on (SAML 2.0).** Admin → Identity & 2FA → SAML: paste the identity provider's metadata URL and TicketHub imports the entity ID, SSO URL and signing certificate (fetched over HTTPS with certificate validation), or fill those three fields in by hand. Give the provider our metadata at `<base>/auth/saml/metadata`, or its ACS URL and entity ID directly. Every assertion must be signed — an unsigned or tampered response is rejected regardless of any other setting — and signature verification is done by the widely used `onelogin/php-saml` toolkit rather than by hand. The email comes from the NameID (emailAddress format) unless you map a specific attribute; optional role mapping works the same way as OIDC. Requires `composer install` (bundled in the Docker image already); the tab says so and disables itself if the package is missing.

**LDAP / Active Directory.** Requires the php-ldap extension. Configure host, port, encryption, a read-only bind account, base DN and user filter (`{login}` is what was typed). On sign-in, unknown emails and directory-linked accounts are verified against the directory, profile attributes are synced, and `memberOf` can map roles. Local accounts keep local passwords; 2FA still applies. When an existing local account first signs in through the directory, its old local password is removed, so it can't come back into use if LDAP is turned off later. A local Administrator is never linked to a directory or SSO identity that has the same email; it stays the break-glass account and signs in with its password.

**Notification preferences.** Account → Notifications: per-event email and in-app checkboxes, plus "Daily digest instead of instant email". The digest is sent by `php spark tickethub:digest` (schedule daily; `--dry-run` previews).
<!-- /SECTION: identity -->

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
**Organizations.** Admin → Organizations: name, email domain, notes. "Auto-assign by email domain" attaches every person with a matching email who has no organization yet. The People dialog has an Organization select, and the ticket list can filter by organization.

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

**Languages.** The interface ships in English and French: the portal, sign-in pages, dashboard, ticket queue and ticket view are translated; the other agent and admin screens are still English for now. Switch with the EN/FR links in the portal footer or the account menu; the choice lasts for the browser session. Otherwise visitors get their browser's language when TicketHub has it, and the site default (Admin → Business hours → Default language) when it doesn't. Adding a language is a copy of `app/Language/en/`; see [docs/i18n.md](docs/i18n.md).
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
| `php spark tickethub:retention` | daily (off-hours) | Purges closed tickets, audit rows and webhook deliveries older than the retention settings. |

```cron
*/5 * * * * cd /var/www/tickethub && php spark tickets:cron        >> writable/logs/cron.log 2>&1
*/5 * * * * cd /var/www/tickethub && php spark tickethub:webhooks  >> writable/logs/cron.log 2>&1
0 7 * * *   cd /var/www/tickethub && php spark tickethub:digest    >> writable/logs/cron.log 2>&1
30 3 * * *  cd /var/www/tickethub && php spark tickethub:retention >> writable/logs/cron.log 2>&1
```

Other useful commands: `php spark tickethub:setup` (first administrator),
`php spark pdq:test` (check the PDQ Connect key), `php spark migrate --all`,
`php spark routes`.

## Upgrading

Back up, pull the release, run `php spark migrate --all`, clear
`writable/cache/`. Release-specific notes and the full procedure are in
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
```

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
CodeIgniter is © the CodeIgniter Foundation, MIT licensed.
