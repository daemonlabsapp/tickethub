# Backing up TicketHub

A complete backup is three things. Back up all three, because the first two
can't be fully used without the third:

| What | Where | Why |
|---|---|---|
| The database | MySQL / MariaDB | Tickets, people, settings, audit log |
| Attachments | `writable/uploads/` | Files attached to tickets and replies, and the logo and favicon from Admin → Branding |
| **The encryption key** | `encryption.key` in `.env` | Unlocks the secrets stored in the database |

## Why the encryption key matters

TicketHub encrypts secrets before it stores them in the database: the SMTP
password, the Entra client secret (sign-in and the Microsoft 365 mailbox),
the OpenID Connect client secret, the LDAP bind password, the PDQ API key,
the inbound-email secret, every webhook's signing secret, and every user's
two-factor (TOTP) secret.

A database restored without the key it was written with still works for
tickets and people, but none of those secrets can be read any more. Mail
stops, single sign-on and directory sign-in stop, webhooks stop, and
**everyone with two-factor authentication is locked out** until an
administrator resets their 2FA and they enrol again. There is no way to get
the secrets back from the database alone.

Keep the key **apart from the database dump**, for example in your password
manager or secrets vault. Someone holding both can decrypt the stored secrets;
someone holding only the dump can't. The key normally never changes, so you
only need to save it once, and again if you ever rotate it.

## Manual install

```bash
# 1. Database
mysqldump --single-transaction -u tickethub -p tickethub > tickethub-$(date +%F).sql

# 2. Attachments
tar czf uploads-$(date +%F).tgz -C /var/www/tickethub writable/uploads

# 3. The encryption key (once): copy this line somewhere safe
grep '^encryption.key' /var/www/tickethub/.env
```

## Docker

The generated settings, including the encryption key, are in the `app_config`
volume (`/etc/tickethub/.env` in the container). Attachments are in the
`app_writable` volume and the database is in `db_data`.

```bash
cd docker

# 1. Database
docker compose exec -T db sh -c 'mariadb-dump --single-transaction -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"' > tickethub-$(date +%F).sql

# 2. Attachments
docker compose exec -T app tar cz -C /var/www/html writable/uploads > uploads-$(date +%F).tgz

# 3. The encryption key (once)
docker compose exec app grep '^encryption.key' .env
```

Then put the key into the Docker `.env`, next to `compose.yaml`:

```
ENCRYPTION_KEY=hex2bin:...
```

With `ENCRYPTION_KEY` set, the key no longer depends on the `app_config`
volume. A rebuilt or lost volume, or a move to another host, gets the same
key back on the next start. Back up the Docker `.env` the same way as the key
itself, because it also holds `DB_PASSWORD`.

## Restoring

1. Install the same TicketHub version as the backup, or a newer one (the
   migrations bring an older database up to date).
2. Put the **original** `encryption.key` in `.env` (Docker: `ENCRYPTION_KEY` in
   the Docker `.env`) **before** the first start. Don't run
   `php spark key:generate` on a restored install: it writes a new key.
3. Load the database dump, then unpack the attachments into `writable/uploads/`
   (owned by the PHP user).
4. Run `php spark migrate --all` and `php spark cache:clear` (Docker runs both on
   start).
5. Check Admin → Email settings with *Send test*, and sign in once with SSO and
   with 2FA if you use them. All three only work if the key is the right one.

## If the key is lost

The data is fine, but the stored secrets have to be entered again:

1. Generate a new key: `php spark key:generate`. Docker: set a new
   `ENCRYPTION_KEY` in the Docker `.env`, made with
   `php -r 'echo "hex2bin:", bin2hex(random_bytes(32)), PHP_EOL;'`, then
   `docker compose up -d`.
2. Re-enter the secrets listed above in the Admin area (Email settings,
   Single sign-on, Identity & 2FA, Integrations). For webhooks, delete and
   re-create each one to get a new signing secret, then give it to the
   receiver.
3. Reset two-factor authentication for every user who had it (Admin →
   Identity & 2FA). They enrol again at their next sign-in.
