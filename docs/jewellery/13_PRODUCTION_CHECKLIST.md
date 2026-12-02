# 13 — Production checklist (Phase 12 readiness review)

Written 2026-12-01 from the Phase 12 audit. Everything marked **verified** has a test in this repository
(SQLite, in-memory). Everything marked **NOT verified** has not been run here and must be checked on the real server.

## 1. Database users (immutability depends on this)

The ledger (`journals`, `journal_money_lines`, `journal_gold_lines`) and the audit trail (`audit_logs`) are
append-only, and on MySQL that is enforced by **triggers** created by the migrations. A database user that can
`DROP`, `ALTER`, `TRUNCATE` (needs DROP on MySQL) or `TRIGGER` can remove those triggers and then rewrite history.
So use **two** MySQL users:

| User | Used by | Grants (on the one product database only) |
|---|---|---|
| `zj_migrate` | `php artisan migrate --force` during a deploy, run by a person | `ALL PRIVILEGES` on `zaylotix_jewellery.*` (needs CREATE, ALTER, DROP, INDEX, REFERENCES, TRIGGER; with binary logging on, also `log_bin_trust_function_creators=1` or SUPER for triggers) |
| `zj_app` | the running app (`.env` `DB_USERNAME`), cron, queue | `SELECT, INSERT, UPDATE, DELETE, LOCK TABLES, SHOW VIEW` only. **No** DROP, ALTER, TRUNCATE, TRIGGER, CREATE, INDEX, GRANT, FILE, SUPER |

```sql
CREATE USER 'zj_app'@'localhost' IDENTIFIED BY '<long random>';
GRANT SELECT, INSERT, UPDATE, DELETE, LOCK TABLES, SHOW VIEW ON zaylotix_jewellery.* TO 'zj_app'@'localhost';
```

Put `zj_migrate` credentials in the environment only for the duration of a deploy's migrate step
(e.g. `DB_USERNAME=zj_migrate DB_PASSWORD=... php artisan migrate --force`), never in the persistent `.env`.

Consequences you must know about (**NOT verified on MySQL — reasoning from code**):

* `zaylotix:backup` runs as `zj_app`. Without the TRIGGER privilege MySQL's `SHOW TRIGGERS` returns nothing, so the
  nightly dump will **not contain the immutability triggers**. A database rebuilt from that dump alone has no
  append-only protection. Restore procedure therefore = load the dump into an empty database **and then re-create the
  triggers** (run the trigger-creating migrations against a fresh schema with `zj_migrate`, or take a separate
  schema-only dump with `zj_migrate` that includes triggers). Check with `SHOW TRIGGERS` after any restore.
* The admin panel's **Restore** button (`Admin\BackupController::restore`) runs as `zj_app`, executes the dump on the
  *live, populated* database and then `migrate --force`. The dump is produced with `add-drop-table => false`, so its
  `CREATE TABLE` statements will fail on existing tables, and `migrate` needs ALTER/CREATE. Under the least-privilege
  user this path is expected to **fail** (it takes a safety backup first and reports the error). Treat restore as a
  manual operator procedure with `zj_migrate` on an empty database, not as a button. This could not be tested here
  (no MySQL may be touched from this machine).

## 2. `.env` (from `.env.production.example`) — reviewed

* `APP_ENV=production`, `APP_DEBUG=false`, `LOG_LEVEL=error` — correct (asserted by `SessionHardeningTest`).
* `APP_KEY` — generate once (`php artisan key:generate`), back it up **separately from the database backups**:
  party NIDs and WhatsApp credentials are encrypted with it; a backup restored without the original key cannot decrypt them.
* `SESSION_DRIVER=database`, `SESSION_SECURE_COOKIE=true`; `config/session.php` defaults `http_only=true`,
  `same_site=lax` (verified). `SESSION_ENCRYPT=false` is acceptable (session holds ids, not secrets).
* `DB_DATABASE` must be `zaylotix_jewellery[_suffix]` or listed in `ZAYLOTIX_DB_ALLOWLIST` (DatabaseGuard refuses
  anything else, and refuses SQLite files outright).
* `QUEUE_CONNECTION=database`, `CACHE_STORE=database` — fine for one server.
* `BACKUP_DISK=local` — local only; see §5 for offsite.
* `MAIL_MAILER=log` — set a real mailer if password-reset/notification mail is wanted.
* `APP_URL` must be the real `https://` URL (production forces the https scheme in `AppServiceProvider`).

## 3. Scheduler and queue

One cron line, every minute (the host has `proc_open`/`exec` disabled, so all jobs run in-process via `Schedule::call`):

```
* * * * * cd /full/path/to/app && php artisan schedule:run >> /dev/null 2>&1
```

It runs: `zaylotix:expire-subscriptions` 00:05, `zaylotix:payment-reminders` 08:00, `zaylotix:backup` 02:00, and
`queue:work --stop-when-empty --max-time=50 --tries=1` every minute (no long-running worker needed).
Recommended additions (manual, weekly): `php artisan zaylotix:ledger:verify` and `php artisan zaylotix:audit:verify` —
both must exit 0 (verified clean on a generated dataset by `BackupRestoreDrillTest`).

## 4. Storage and permissions

* `storage/` and `bootstrap/cache/` writable by the PHP user only (`chmod -R 750`, owner = PHP user); nothing else writable.
* Mortgage item photos go to the **private** `local` disk (`storage/app/private/mortgages/<business>/`) under random
  40-character names and are served only through the permission-gated route `app.mortgages.photo`
  (verified: `UploadSafetyTest` — PHP, SVG, HTML-disguised-as-JPG and >4 MB uploads are refused).
* Shop/platform logos go to the `public` disk (random names; logos are public by nature). Run `php artisan storage:link` once.
* Web server document root must be `public/` only.

## 5. Backups

* Nightly `zaylotix:backup` 02:00 to `BACKUP_DISK`. **Copy every backup off the server daily** (another machine or
  object storage). A backup on the same disk as the database is not a backup.
* Keep `APP_KEY` with the offsite copies (separately secured), see §2.
* Do a real restore drill on a **separate** MySQL database at least once before go-live and after every major
  upgrade: restore → re-create triggers → `zaylotix:ledger:verify` → `zaylotix:audit:verify` → compare the trial
  balance on Accounts page with the production figure for the same date.
* What is verified here: a full logical copy (schema → rows → indexes/triggers) of the SQLite test database carries
  every ledger/audit table and reproduces identical per-account trial-balance totals (`BackupRestoreDrillTest`).
  What is **not**: the MySQL dump/restore itself.

## 6. HTTPS and headers

* Terminate TLS at the web server; redirect port 80 to 443. Make sure the proxy forwards `X-Forwarded-Proto` and
  that Laravel trusts it, otherwise `$request->isSecure()` is false behind the proxy.
* **HSTS:** the app sends `Strict-Transport-Security: max-age=31536000; includeSubDomains` only when the request is
  HTTPS **and** `APP_ENV=production` (tested in `ContentSecurityPolicyTest`). Drop `includeSubDomains` in
  `SecurityHeaders` first if any subdomain still serves plain HTTP.
* The app sends `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`,
  `Permissions-Policy`, `Cache-Control: no-store` on every response (verified).
* **Content-Security-Policy** (`app/Http/Middleware/SecurityHeaders.php`): a fresh 128-bit nonce per request, passed
  to `Vite::useCspNonce()` (every `@vite` tag) and used on both inline scripts in `app.blade.php` (theme bootstrap,
  Ziggy `@routes`). Policy:
  `default-src 'self'; script-src 'self' 'nonce-...'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com;
  img-src 'self' data: blob:; font-src 'self' https://fonts.gstatic.com data:; connect-src 'self';
  frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'`. No `unsafe-eval`, no inline script.
  * `style-src 'unsafe-inline'` is deliberate: ~70 Vue components use static `style="..."` attributes and Inertia's
    progress bar injects an un-nonced `<style>`; inline CSS cannot run script.
  * Google Fonts are loaded by the layout, hence the two font origins. Self-host the fonts to drop them.
  * In `APP_ENV=local` with `public/hot` present (Vite dev server running) its origin (+ `ws:`) is added to
    script/style/connect. Never in any other environment.
  * `frame-ancestors 'none'` is stricter than `X-Frame-Options: SAMEORIGIN`; nothing in the app frames itself.
* **Rollout:** first deploy with `CSP_REPORT_ONLY=true` in `.env` (header becomes
  `Content-Security-Policy-Report-Only`; nothing is blocked), click through POS, item labels/barcodes, every print
  page, settings logo upload (blob preview), halkhata `wa.me` links, login/logout, admin; check the browser console
  for CSP violations; then set it to `false` (or remove it) and `php artisan config:cache`.
* **Not verified in a real browser** (only by feature tests on the rendered HTML/header). Reviewed by code search:
  axios/fetch are same-origin (`connect-src 'self'`); jsbarcode renders inline SVG/canvas (no network); QR codes and
  logo previews are `data:`/`blob:` images; `window.print()` and `wa.me` / zaylotix.com links are navigations, not
  fetches. Uncertain: Vue's hoisted static markup with `style` attributes (covered by `unsafe-inline`), and any
  future third-party widget/script, which will be blocked until its origin is added.
## 7. Dependency audit (run 2026-12-01)

* `composer audit`: **No security vulnerability advisories found.**
* `npm audit`: 15 advisories (2 critical, 8 high, 5 moderate), all in packages listed under devDependencies;
  `npm audit --omit=dev` reports 0. **But** `vue` (3.5.40) and `axios` (1.18.1) are bundled into the browser build, so
  "dev only" is not the whole story:
  * `vue` / `@vue/server-renderer` < 3.5.42: XSS in SSR attribute rendering — this app does not use SSR (no
    `resources/js/ssr.js`), so not exploitable here; upgrade anyway.
  * `axios` ≤ 1.19.0: prototype-pollution gadgets, header injection, ReDoS — mostly Node adapters; upgrade.
  * `vite`, `concurrently`/`shell-quote`, `postcss`, `vitest`, etc.: build/dev-time tooling only, never deployed.
  * Action: `npm update vue axios` (and `npm audit fix`), then rebuild and re-test on a dev machine. Not done in
    Phase 12 (no npm build allowed in this session).

## 8. Deploy steps (each release)

1. `php artisan down`
2. upload code; `composer install --no-dev --optimize-autoloader`
3. `DB_USERNAME=zj_migrate DB_PASSWORD=... php artisan migrate --force`
4. `php artisan config:cache && php artisan route:cache && php artisan view:cache`
5. `php artisan zaylotix:ledger:verify && php artisan zaylotix:audit:verify && php artisan zaylotix:integrity:verify` (the last checks every immutability trigger listed in `config/zaylotix.php` → `immutable_triggers`)
6. `php artisan up`

## 9. What Phase 12 did NOT verify (stated plainly)

* MySQL triggers on a live server (creation privileges, binlog settings, that they actually block UPDATE/DELETE there).
  All trigger tests in this repo run on SQLite.
* MySQL backup (`ifsnop/mysqldump-php`) and the admin restore path — never executed here.
* Any real browser: rendering, CSP behaviour, cookie flags as actually set over HTTPS, service worker.
* Offline operation: **the app has no verified offline capability**; it needs the server reachable.
* Hardware: receipt/label printers, barcode scanners, cash drawers — not tested.
* Load beyond the single-process SQLite measurements in `QueryCountTest` (no concurrent-user load test).
