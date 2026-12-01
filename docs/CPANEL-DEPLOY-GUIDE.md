# goglobia — cPanel Deploy & Go-Live Guide

**What this is:** the single, cPanel-specific runbook for deploying goglobia (PHPTRAVELS
v10 fork) on a cPanel host and taking it live safely. Every step is written in cPanel UI
terms (File Manager, MySQL Wizard, Cron Jobs, AutoSSL, MultiPHP) with the Terminal
equivalent where cPanel exposes one. It folds in the hardening fixes shipped on
2026-12-01 and the six go-live blockers.

**Verified against the actual repo** on 2026-12-01: `.env` keys, DB connection shape
(`config.php` reads `.env` via `parse_ini_file`), the `/cron/run` endpoint, and the PHP
target are all confirmed from source. Where a claim is a host-side convention (paths,
cPanel panel names) it is marked as such.

> **Legend:** 🔴 blocker (do not take public traffic without it) · 🟡 strongly
> recommended · 🔎 verify step. The interactive version of the blocker list lives in the
> Go-Live artifact; this doc is the full mechanical how-to behind it.

---

## 0. Before you start — facts about this app

- **Stack:** framework-less PHP, **target PHP 8.1–8.3** (the app uses `array|false`
  union return types; mpdf/mpdf ^8.3 and stripe-php ^9.9 are vendored under `vendor/`).
  Pick **PHP 8.1, 8.2, or 8.3** in cPanel — not 7.x, not 8.4+ (untested here).
- **Entry points:** `index.php` (main app) and `updates.php` (standalone updater). The
  root `.htaccess` rewrites everything else to `index.php`.
- **Config:** `.env` (INI format, read server-side only) + the `settings` DB table
  (row id=1). Dependencies are **already vendored** in `vendor/` — you do **not** run
  `composer install` on the server.
- **Writable dirs the app needs:** `app/cache/` (i18n compile cache) and `uploads/`
  (user/admin files). Everything else can be read-only.
- **Production path convention:** `/home/<cpaneluser>/public_html/` (seen in the app's
  own error_log as `/home/goglobia/public_html/`). Substitute your own cPanel username.

---

## 1. Get the code onto the server  (File Manager)

1. **cPanel → Files → File Manager**, go to `public_html` (or the subdomain's document
   root if goglobia runs on a subdomain — see §1a).
2. Upload the project as a single **.zip** (fast; one transfer beats thousands of small
   files over FTP). Use **Upload**, then back in File Manager select the zip →
   **Extract**.
3. Confirm the project root is correct: `index.php`, `config.php`, `.htaccess`,
   `vendor/`, and `app/` must sit **directly** in the document root — not inside a
   nested `goglobia/` subfolder. If the zip extracted into a subfolder, move the
   contents up one level (Select All → Move → `/public_html`).
4. **Show hidden files** in File Manager (Settings ▸ "Show Hidden Files (dotfiles)") so
   you can see `.htaccess` and `.env`.

### 1a. Subdomain / addon-domain docroot (if not the primary domain)
If goglobia is on `app.yourdomain.com` or an addon domain, its document root is whatever
cPanel set when you created the subdomain (often `/home/<user>/app.yourdomain.com` or a
folder under `public_html`). Deploy into **that** docroot and use it everywhere this
guide says `public_html`.

---

## 2. Create the database  (MySQL® Database Wizard)

cPanel prefixes DB and user names with your account (e.g. `cpuser_goglobia`).

1. **cPanel → Databases → MySQL® Database Wizard.**
2. **Step 1 — New Database:** name it e.g. `goglobia` → created as `cpuser_goglobia`.
3. **Step 2 — New User:** create a user e.g. `cpuser_gg` with a strong generated
   password. **Save the password** — it goes in `.env` next.
4. **Step 3 — Privileges:** grant **ALL PRIVILEGES** (the app's self-healing schema does
   `ALTER TABLE` at runtime, so it needs DDL on its own DB; see §8). This is scoped to
   this one database only — that is the least-privilege boundary cPanel gives you.
5. **Import the schema:** **cPanel → Databases → phpMyAdmin** → select
   `cpuser_goglobia` → **Import** → upload `install/db.sql` from the project. (Or, if
   you are migrating an existing DB, import your dump instead — but then run the admin
   **Database Update** tool afterwards, see §8.)

> **Host:** on cPanel the DB host is almost always `localhost`. Keep `DB_HOST=localhost`
> unless your host documents otherwise.

---

## 3. Create and lock down `.env`  🔴  (File Manager editor)

The app reads these keys (verified in `config.php`). Create `.env` in the document root
(File Manager → **+ File** → `.env`, then **Edit**). Minimum contents:

```ini
DB_TYPE=mysql
DB_HOST=localhost
DB_DATABASE=cpuser_goglobia
DB_USERNAME=cpuser_gg
DB_PASSWORD=the-password-from-step-2

APP_NAME=GoGlobia
APP_ENV=production
APP_DEBUG=false
APP_URL=https://yourdomain.com/

RECORDS_PER_PAGE=10
TIMEZONE=Africa/Lagos
SESSION_TIMEOUT=3600
HASH_ALGORITHM=sha256

LICENSE_KEY=ORD-XXXXXXXX-XXXXX

; --- secrets: generate FRESH, unique values (Terminal: openssl rand -hex 32) ---
JWT_SECRET=<32+ random bytes hex>
REMEMBER_ME_SECRET=<32+ random bytes hex>
RESET_SECRET=<32+ random bytes hex>
API_LAYER_KEY=<your api-layer key or leave the installer default>

; --- updater gate: REQUIRED (the /updates installer now fails closed) ---
UPDATES_SECRET=<32+ random bytes hex>
; UPDATES_ALLOWED_IPS=1.2.3.4   ; optional extra layer, comma-separated

; --- optional: lock the cron endpoint ---
CRON_SECRET=<32+ random bytes hex>
```

Notes grounded in the code:
- 🔴 **`APP_DEBUG=false`** — with it `true`, the error handler can show stack traces
  (Whoops) to visitors. Dev mode is also auto-enabled for `localhost`/`127.0.0.1` hosts,
  so it will *not* trigger on your real domain, but set this anyway.
- 🔴 **`APP_URL`** must be your real `https://` domain **with a trailing slash** — every
  gateway callback, email link, and redirect is built from it.
- 🔴 **`APP_ENV=production`** — the installer sets this; confirm it survived.
- 🟡 **Generate the secrets fresh.** `JWT_SECRET` is now env-driven (the old hardcoded
  default was removed from the code), but it is only as safe as the value you put here.
  Do not reuse a value from a dev `.env` or any doc.

### 3a. 🔴 Permissions on `.env`
`.env` holds the DB password and all secrets. In **File Manager → right-click `.env` →
Change Permissions**, set **0600** (owner read/write only; untick all Group and World
boxes). Terminal equivalent:

```
chmod 600 .env
```

🔎 Verify it is **not** reachable over the web (should be blocked by the hardened
`.htaccess`, see §7):

```
curl -s -o /dev/null -w "%{http_code}\n" https://yourdomain.com/.env     # want 403
```

---

## 4. Pick the PHP version  (MultiPHP Manager / PHP Selector)

1. **cPanel → Software → MultiPHP Manager** (or **Select PHP Version** on some hosts).
2. Set the domain to **PHP 8.1, 8.2, or 8.3**.
3. **Extensions** (PHP Selector → Extensions, or ask your host): ensure these are
   enabled — the app uses them: `pdo_mysql`, `mbstring`, `curl`, `openssl`, `gd`
   (image/photo tools), `zip`, `json`, `fileinfo` (MIME checks on uploads), `intl`.
4. **PHP settings** worth raising for PDF/upload work: `upload_max_filesize` and
   `post_max_size` ≥ 16M, `memory_limit` ≥ 256M, `max_execution_time` ≥ 60.

> No `composer install` on the server — `vendor/` ships with the project.

---

## 5. Writable directories  (File Manager → Change Permissions)

The app compiles i18n into `app/cache/` and writes uploads into `uploads/`. On most
cPanel hosts (PHP runs as your user via suPHP/FPM) **0755** on these dirs is enough; only
use 0775/0777 if your host runs PHP as a different user and writes fail.

- `app/cache/` → 0755 (writable by the owner)
- `uploads/` and its subtree → 0755

🔎 After the first page load, confirm `app/cache/` has generated
`php_i18n_*_T_*.cache.php` files — that proves PHP can write there.

---

## 6. SSL / HTTPS  🔴  (SSL/TLS Status · AutoSSL)

1. **cPanel → Security → SSL/TLS Status.** Select the domain (and `www`) → **Run
   AutoSSL**. Wait for the green "valid certificate" state. (If AutoSSL is unavailable,
   use **SSL/TLS → Let's Encrypt** or install a purchased cert under **Manage SSL
   Sites**.)
2. **Force HTTPS:** **cPanel → Domains** → toggle **Force HTTPS Redirect** on for the
   domain. (If your cPanel lacks that toggle, the redirect can live in `.htaccess` — ask
   before adding it so it doesn't fight the app's rewrite rules.)
3. Confirm `APP_URL` in `.env` uses `https://`.

Why it's a blocker: the app only emits **HSTS** and sets the **Secure** session-cookie
flag when the request is HTTPS (both already coded in `config.php`). Without TLS, login
and session cookies travel in clear text.

🔎 Verify:
```
curl -sI http://yourdomain.com/  | grep -i location           # should 301 → https
curl -sI https://yourdomain.com/ | grep -i strict-transport   # HSTS header present
```

---

## 7. Remove the installer & stray files  🔴  (File Manager)

1. 🔴 **Delete `install/`** — the wizard does not self-delete and can drop/recreate
   tables. File Manager → select `install` → **Delete**. (The `/install` route already
   returns 403, but remove the directory too.)
2. 🔴 **Delete any DB dump / internal reports** that were uploaded with the project:
   `goglobia_live (3).sql`, `*.docx`, `*.pdf` report files at the root. A DB dump in the
   web root is a full-customer-data leak waiting for one misconfig.
3. 🟡 **Point PHP `error_log` outside `public_html`.** In MultiPHP INI Editor (or a
   custom `php.ini`/`.user.ini`) set `error_log = /home/<cpuser>/logs/php_error.log` and
   create that dir. The app's `error_log` file is HTTP-blocked by the hardened
   `.htaccess` and email PII is already redacted from it, but keeping it out of the web
   root is belt-and-braces.

The hardened root `.htaccess` (shipped, commit `4e29bac6`) already denies web access to
dotfiles, `*.sql`, `*.log`/`error_log`, dependency manifests, and archives — while still
serving the OpenAPI `*.yaml` docs and `uploads/visa/gallery/` public images. It only
works if the vhost honors it (see §10 V1).

---

## 8. Database schema / migrations  🔴  (phpMyAdmin + admin tool)

- If you imported `install/db.sql` fresh (§2), the schema is current.
- The app has **no migration runner**; it self-heals missing columns at runtime via
  `SHOW COLUMNS` + `ALTER TABLE` (needs the DDL grant from §2.4).
- 🔴 **Known seam:** the file updater does **not** auto-apply schema changes shipped as
  `install/db.sql`. After any code update, run the admin **Database Update** tool once:
  **admin → `/admin/updates/database`** → apply pending changes. This diffs the live DB
  against `install/db.sql` and applies the gap. (SQL comes only from the shipped file,
  never the client.)

---

## 9. Cron / scheduler  🔴  (Cron Jobs)

All background jobs (reminders, reconciliation, currency updates, hold expiry) run behind
**one** endpoint — `/cron/run` — driven by a central registry. The entire crontab is one
line.

1. **cPanel → Advanced → Cron Jobs.**
2. **Common Settings → Once Per Minute (`* * * * *`)**, or set the five fields to
   `* * * * *`.
3. **Command:**
   ```
   curl -s "https://yourdomain.com/cron/run" > /dev/null 2>&1
   ```
   If you set `CRON_SECRET` in `.env`, append it so the endpoint accepts the call:
   ```
   curl -s "https://yourdomain.com/cron/run?key=YOUR_CRON_SECRET" > /dev/null 2>&1
   ```
4. Set the cron account's email to silence per-run mail, or keep the `> /dev/null 2>&1`
   which already discards output.

Notes from the code:
- `/cron/run` is **open when `CRON_SECRET` is unset** (so a schedule never silently
  breaks on deploy); setting `CRON_SECRET` locks it (compared constant-time). Setting it
  is recommended.
- There is a **page-load self-tick fallback**, so on a trafficked site jobs still run
  without a crontab — but install the cron anyway for a quiet/low-traffic site.
- 🔎 Observe runs: **admin → Reports → Cron Jobs**.

---

## 10. Go-live blockers, in cPanel terms  🔴

These are the six gating items (B1–B6 in the Go-Live artifact), mapped to the sections
above. All are config/server actions — none require code.

| # | Blocker | Where | Done when |
|---|---------|-------|-----------|
| B1 | Delete DB dump + reports from web root | §7.2, File Manager | `curl .../goglobia_live*.sql` → 403/404 and file gone |
| B2 | `.env` perms 0600 | §3a, File Manager / Terminal | `ls -l .env` → `-rw-------` |
| B3 | `APP_DEBUG=false` + real `https` `APP_URL` | §3, `.env` editor | grep confirms both |
| B4 | Remove `install/` | §7.1, File Manager | `curl .../install/` → 403/404 |
| B5 | Set `UPDATES_SECRET` | §3, `.env` editor | updater returns 403 without the secret |
| B6 | HTTPS + force redirect | §6, AutoSSL + Domains | `http` → 301 `https`, HSTS header present |

---

## 11. Strongly recommended  🟡

- 🟡 **Set a valid license key.** `LICENSE_KEY=ORD-…` in `.env`, or via the admin
  license screen. Logins are blocked until the license validates (real keys match
  `^ORD-`; the local/dev host bypass does **not** apply on your real domain).
- 🟡 **Rotate every secret** that ever lived in a dev `.env`, git, or a screenshot: DB
  password, `JWT_SECRET`, `API_LAYER_KEY`, payment-gateway keys (stored in the
  `payment_gateways` table), AI keys (`settings.ai_configuration`).
- 🟡 **Payment gateways → LIVE.** admin → Payment Gateways: live credentials for each
  enabled gateway (Paystack / Flutterwave / Stripe / Adyen) and webhook URLs pointing at
  the production domain. The money spine re-verifies server-side against whatever keys
  are configured.
- 🟡 **Suppliers → live credentials.** Each enabled supplier module needs real API
  creds. Some supplier modules connect with their **own** DB creds — confirm each is
  correct (misconfigured supplier DB creds are a common runtime failure here).
- 🟡 **Timezone + server clock.** `TIMEZONE` in `.env` set to your operating zone; the
  app pins the MySQL session TZ to match PHP, so a skewed clock shifts every booking
  date, reminder window, and hold expiry.
- 🟡 **Notifications.** Configure at least email (SMTP/provider) in admin; WhatsApp/SMS
  if used. A placeholder WhatsApp number silently drops delivery.

---

## 12. Live smoke test — prove it before announcing  🔎🔴

Run against the **production** domain once §1–§10 are done.

1. 🔎 **Security denies hold on your Apache.** `.htaccess` only works if the vhost allows
   overrides. If any of the first three return 200, set **AllowOverride All** for the
   vhost (ask your host) or fold the deny rules into the vhost config.
   ```
   curl -s -o /dev/null -w "%{http_code}\n" https://yourdomain.com/.env             # 403
   curl -s -o /dev/null -w "%{http_code}\n" https://yourdomain.com/composer.json    # 403
   curl -s -o /dev/null -w "%{http_code}\n" https://yourdomain.com/uploads/vault/x  # 403
   curl -s -o /dev/null -w "%{http_code}\n" https://yourdomain.com/openapi-flight.yaml # 200
   ```
2. 🔴 **One real paid booking, end to end.** A single low-value live booking through
   checkout with a live gateway. Confirm: payment captured → booking confirmed →
   invoice/PDF generated → confirmation email (and WhatsApp if enabled) delivered. This
   is the only step that proves money actually moves and inventory is actually fulfilled.
3. 🔎 **Login works** (license validated) and the admin dashboard loads.
4. 🔎 **Cron is firing:** admin → Reports → Cron Jobs shows recent runs.

---

## 13. Already handled in code — do not redo by hand

Shipped and pushed on 2026-12-01 (listed so nobody repeats them manually):

- `4e29bac6` — webroot `.htaccess` denies `.env` / DB dumps / logs / dependency
  manifests (OpenAPI YAML + gallery images still served).
- `57102f4d` — the `/updates` installer **fails closed** when no `UPDATES_SECRET` /
  `UPDATES_ALLOWED_IPS` is set.
- `e2e4f68e` — `uploads/visa` + `uploads/vault` passport/ID PII behind guarded routes +
  read-deny.
- `4227aec4` — customer email PII redacted from `error_log`.
- `config.php` — JWT secret env-driven; `X-Content-Type-Options` / `X-Frame-Options` /
  HSTS-on-HTTPS headers; hardened session cookies; `/install` route returns 403.

---

## 14. Honest residual risk

Two things a deploy checklist cannot retire:

1. **The public updater's trust model** (CLAUDE.md §13): `/updates` pulls file content
   from the official `phptravels.com` → GitHub repo over TLS. Compromise or MITM of that
   chain is RCE. `UPDATES_SECRET` (B5) limits *who* can trigger it; it does not change
   *what* it trusts. Only run updates deliberately.
2. **Production-load behaviour** — anything that only appears under real traffic
   (concurrency on holds, supplier timeouts, gateway webhook timing). The first live paid
   booking (§12.2) plus watching the logs for the first days is how you catch these.

Related docs: `docs/PRE-LAUNCH-CHECKLIST.md` (service-by-service launch detail),
`docs/HARDENED-HTACCESS-2026-11-11.md` (the webroot deny rationale), `docs/CRON.md` (the
cron registry internals), `CLAUDE.md` (architecture + the audited trust boundaries).
```
