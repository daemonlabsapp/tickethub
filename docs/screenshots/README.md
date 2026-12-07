# Screenshots

The website (`docs/index.html` and the guide pages) and the project README use
these images. Each screen comes in two versions: `name.webp` (light) and
`name-dark.webp` (dark), which the pages swap in with
`prefers-color-scheme`. Desktop shots are 1440×900; `portal-phone` is
390×844 at 2x. They are WebP at quality 90.

| Name | Page | Signed in as |
|------|------|--------------|
| `dashboard` | `/app/dashboard` | Maya Ortiz (Administrator) |
| `queue` | `/app/tickets` | Maya Ortiz |
| `ticket` | `/app/tickets/INC-2098` | Maya Ortiz |
| `problems` | `/app/problems` | Maya Ortiz |
| `changes` | `/app/changes` | Maya Ortiz |
| `assets` | `/app/assets` | Maya Ortiz |
| `kb` | `/app/kb` | Maya Ortiz |
| `reports` | `/app/reports` | Maya Ortiz |
| `palette` | `/app/dashboard`, Ctrl+K, "vpn" | Maya Ortiz |
| `admin-sla` | `/app/admin/sla` | Maya Ortiz |
| `admin-rules` | `/app/admin/rules` | Maya Ortiz |
| `admin-branding` | `/app/admin/branding` | Maya Ortiz |
| `portal` | `/portal` | Jordan Whitfield (Requester) |
| `portal-catalog` | `/portal/catalog`, "New laptop" opened | Jordan Whitfield |
| `portal-ticket` | `/portal/tickets/INC-2097` | Jordan Whitfield |
| `portal-kb` | `/portal/kb/1` | Jordan Whitfield |
| `portal-phone` | `/portal` on a phone | Jordan Whitfield |

## Regenerating them

Retake all of them after any change to the palette or layout, so the website
and README don't drift from the product.

1. Use a fresh database, not your working one, so the SLA timers and charts
   are current: the demo seeder dates everything relative to now. Create an
   empty database, point a copy of the app at it, then run
   `php spark migrate --all` and `php spark db:seed TicketHubSeeder`.
2. Tidy the demo data so the screens look like a working desk:

   ```sql
   UPDATE users SET must_change_password = 0;   -- skip the forced password change
   UPDATE tickets SET agent_id = 1 WHERE code IN ('INC-2095', 'INC-2090', 'SR-4382');  -- give Maya a queue
   UPDATE tickets SET problem_id = 1 WHERE code = 'INC-2098';   -- the incident PRB-0044 is about
   DELETE FROM settings WHERE skey = 'inbound_email_secret';    -- the demo's unencrypted secret warning
   ```

3. Serve it with `CI_ENVIRONMENT = production` in its `.env`, so the debug
   toolbar doesn't appear, for example
   `php -S localhost:8095 -t public system/rewrite.php`.
4. Run the capture script with Node 22 or newer and Google Chrome installed:

   ```sh
   node docs/screenshots/capture.mjs http://localhost:8095 docs/screenshots
   ```

   Add a regular expression as a third argument to retake only some, for
   example `"^portal"`. It drives headless Chrome over the DevTools Protocol
   (no packages needed), signs in with the seeded demo accounts, and writes
   both themes of every screen.

Last captured 2026-12-06 from the `main` branch.
