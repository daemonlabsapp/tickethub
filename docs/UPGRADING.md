# Upgrading TicketHub

The running version is `TICKETHUB_VERSION` in `app/Config/Constants.php`; it is
shown at the bottom of the workspace sidebar, in the account menu, in the
portal footer and on the sign-in page. Releases are tagged with the same
number: CI refuses to publish images for a tag `vX.Y.Z` unless the constant
reads `X.Y.Z` and `docker/.env.example` pins `TICKETHUB_VERSION=X.Y`.

## Steps

0. **Check the PHP version** (`php -v`, and the version your web server runs;
   they can differ). Releases after 1.0.0 need **PHP 8.3 or newer**. On an
   older PHP the site and `spark` stop with a version message instead of
   running, so upgrade PHP first. Ubuntu 24.04 ships 8.3; Debian 12 ships
   8.2 and needs a newer PHP from a backport repository. The Docker image
   already includes PHP 8.4.

   **Docker users coming from a pre-release build:** the compose file moved to
   `docker/compose.yaml`, and it now pulls published images and includes Caddy
   on ports 80 and 443. The app no longer publishes port 8080. Settings moved
   from `.env.docker` to a `.env` next to `compose.yaml`: start from
   `docker/.env.example` and carry over `DB_PASSWORD` and `ENCRYPTION_KEY`
   (the `MARIADB_*` lines are gone). Drop the old
   `APP_BASE_URL=http://localhost:8080/`, and set `TICKETHUB_DOMAIN` and
   `TICKETHUB_TLS` instead (see [https.md](https.md)). If your own reverse
   proxy already does HTTPS, use `TICKETHUB_TLS=upstream` and point it at
   port 80. Before 1.1 the image couldn't actually serve pages (see the
   CHANGELOG), so there's no data to migrate.

   **Docker users coming from 1.1:** replace your `compose.yaml` with the new
   [`docker/compose.yaml`](../docker/compose.yaml). It adds an `app_config`
   volume for the generated `.env`, which the PHP user can no longer replace.
   On the first start the existing file, encryption key included, is copied
   there from `writable/`. The log says *moved the generated .env*. With the
   old compose file everything still works, but every start logs a warning.
   This is also a good moment to put the key into `ENCRYPTION_KEY` in the
   Docker `.env` (see [backup.md](backup.md)).

   **Docker users moving to 1.2.2 or later:** the images moved to
   `ghcr.io/daemonlabsapp/`. Replace your `compose.yaml` with the new
   [`docker/compose.yaml`](../docker/compose.yaml), or change
   `ghcr.io/iamtherealtim/` to `ghcr.io/daemonlabsapp/` in its three
   `image:` lines. With the old file, `docker compose pull` stays on 1.2.1.

   **If you use the inbound email webhook (upgrading to 1.2.1 or later):** mail from staff
   addresses sent through the webhook is filed only once **Trusted mail
   server** is filled in (Admin → Email settings → Inbound email), and only
   when the topmost `Authentication-Results` header stamped with that name
   shows a pass. Have your relay pass every `Authentication-Results` header,
   in order, as a list. Mail from requesters is unaffected.

   **Everyone upgrading past 1.2.2 (the December 2026 security fixes):**
   run the migrations as usual (they add two audit columns and one token
   column). Then check:
   - **Inbound email.** Name your **Trusted mail server** for IMAP and for
     the webhook if you have not. Without it, Cc addresses on incoming mail
     are no longer copied onto tickets.
   - **API tokens** made before now keep their expiry (or none), but stop
     working when their person's role changes. Integrations that update
     users through `PATCH /api/users/{id}` need an Administrator token.
   - **SSO.** A saved OIDC or SAML setup keeps its "Create an account on
     first sign-in" choice. LDAP keeps its saved encryption; one saved as
     "None" now warns each time it is saved with LDAP sign-in on.
   - **Knowledge base** articles that show images from other sites now show
     their alt text instead. Upload the image to an article or ticket, or
     link to it.
   - **Docker:** if you set `APP_PROXY_IPS` yourself nothing changes.
     Otherwise the app trusts forwarded addresses only from the networks
     its container is on, which is where Caddy is.
   - People who stayed signed in for more than seven days sign in again
     once, and agents see Delete only if they are supervisors or
     administrators.

   **Everyone coming from 1.1:** the 1.2 migrations add foreign keys and
   move every table to `utf8mb4_unicode_ci`, which rebuilds each table. Back
   up first (step 1) and allow time on a large database. If your `.env` sets
   `database.default.DBCollat`, change it to `utf8mb4_unicode_ci` (Docker
   does this for you). The CHANGELOG lists the rows the migrations may tidy
   or rename on the way.

1. **Back up** the database and the `writable/` directory (attachments,
   sessions, logs live there), and make sure the `encryption.key` from `.env`
   is saved somewhere else too ([backup.md](backup.md) explains why):

   ```bash
   mysqldump -u tickethub -p tickethub > tickethub-$(date +%F).sql
   tar czf writable-$(date +%F).tgz writable
   ```

   **Docker:** run the three commands under
   [Docker in backup.md](backup.md#docker) (database dump, attachments,
   encryption key) *before* pulling. The new image migrates the database as
   soon as it starts, and the only way back from a migration is that dump.

2. **Pull the release.** With git: `git fetch --tags && git checkout vX.Y.Z`,
   where `vX.Y.Z` is the tag you are upgrading to (or `git pull` on a
   tracking branch). With an archive: unpack it over the old tree, then
   restore your `.env` if the unpack replaced it. `.env` is never part of a
   release.

   **Docker:** set `TICKETHUB_VERSION` in the Docker `.env` to the release
   line you are moving to (for example `1.2`), then
   `docker compose pull && docker compose up -d`. The app container runs the
   migrations on start (step 3), so with Docker go straight to step 6.
   Staying on one line (`TICKETHUB_VERSION=1.2`, not `latest`) means a pull
   only ever brings that line's fixes, never an unplanned feature release.

3. **Run the migrations.** Every schema change ships as a migration; they are
   idempotent and safe to re-run. `--all` includes the migrations of every
   module, as the Docker image does:

   ```bash
   php spark migrate --all
   ```

   Check with `php spark migrate:status` — every row should read as applied.

4. **Clear the cache** so config, settings and compiled views pick up the new
   code:

   ```bash
   php spark cache:clear
   ```

5. **Check the cron entry.** The background job must still point at the
   right path and run as the web user:

   ```
   */5 * * * * cd /var/www/tickethub && php spark tickets:cron >> writable/logs/cron.log 2>&1
   ```

   Run it once by hand (`php spark tickets:cron`) and confirm it exits 0.

6. **Read the release notes** for anything that needs a settings change (new
   options in the Admin area, new `.env` keys in `env.production.example`).

7. **Smoke test**: sign in, open a ticket, load the portal, and look at the
   version string in the sidebar.

If anything is wrong, restore the database dump and `writable/`, check out the
previous tag, and run `php spark cache:clear` again. Migrations can be stepped
back with `php spark migrate:rollback`, but restoring the dump is simpler and
safer.

## How migrations are versioned

Migration files live in `app/Database/Migrations/` and are named with a
timestamp prefix, `YYYY-MM-DD-HHMMSS_Description.php` (for example
`2026-03-14-101500_AddTicketSlaPauseColumns.php`). CodeIgniter runs them in
timestamp order and records each applied file in the `migrations` table, so:

- a release can contain any number of migrations and `php spark migrate --all`
  applies only the ones your database has not seen;
- two developers can add migrations in parallel without renumbering — the
  timestamp orders them;
- never rename or edit a migration that has shipped; add a new one that
  corrects it.

Create a new one with `php spark make:migration AddSomething`, which writes the
timestamped file for you.
