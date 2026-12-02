# Zaylotix Jewellery ERP — Repository Audit & Transformation Plan

Status: **Audit and plan as written at the start (2026-11-29), amended where the build differs — see §10.** Current progress and evidence live in `STATUS.md`.
Every number below was measured in this tree, not estimated. Where something could not be verified it is marked **UNVERIFIED**.

---

## 0. Safety state (the first thing that was fixed)

| Finding | Evidence | Action taken |
|---|---|---|
| `.env` pointed at the original POS database | `DB_DATABASE=byapari`, `DB_USERNAME=root`, empty password, on the same local MariaDB 10.4 server that hosts ~25 other databases (`byapari`, `zaylotix`, `zaylotix_crm`, `zaylotix_qa`, …) | `.env` repointed to a new database `zaylotix_jewellery` with a **least-privilege user** that can only see/modify that one schema. Verified: reading `byapari.*` as that user returns `ERROR 1142 SELECT command denied`. |
| Root `.env` shared the original `APP_KEY` | same key would decrypt the old app's cookies/encrypted columns | New `APP_KEY` generated. |
| New database did not exist | `SHOW DATABASES` (read-only) | Created empty, `utf8mb4_unicode_ci`, 0 tables. |
| Old app data shipped inside the repo | see §2 | Quarantined out of the project (see §2). |

Nothing was dropped, truncated, or modified in any pre-existing database. The only server-side writes were: `CREATE DATABASE zaylotix_jewellery`, `CREATE USER zaylotix_jewellery` (+ one password rotation), `GRANT … ON zaylotix_jewellery.*`. After the work, the original `byapari` database still has all 104 tables (checked read-only as root).

**A gap was found and fixed in my own first safety design.** The first version of `DatabaseGuard` hooked `Connection::beforeExecuting`, which only runs for statements. `php artisan db:show` (and any code calling `getPdo()` directly) bypassed it: with `DB_DATABASE=byapari` forced, the connection attempt was rejected by MySQL's own privilege check, not by the guard. The guard now also wraps the lazy PDO factory, so no socket is opened to a refused database; there is a regression test (`test_even_a_bare_getpdo_is_refused_before_any_socket_is_opened`) and a mutation check (guard disabled → 6 failures / 2 errors). Residual known limit: code that builds its *own* PDO outside Laravel (the pure-PHP `Mysqldump` backup) must call `DatabaseGuard::assert()` itself, which `zaylotix:backup` now does.

---

## 1. Existing architecture summary

- **Stack:** Laravel 12 (`composer.json: ^12.0`), PHP 8.2, Vue 3 + Inertia 2 (server-driven SPA, `resources/js/Pages/**` ↔ `Inertia::render`), Vite 7, Tailwind 3, MySQL/MariaDB (SQLite `:memory:` for tests per `phpunit.xml`).
- **Size:** 97 models, 121 controllers (91 `App/`, 22 `Admin/`, 4 `Api/`), 70 artisan commands, 52 `Support/` classes, 23 policies, **218 migrations**, 110 Vue pages + 17 components, 295 feature tests (+6 unit). Last recorded green run (their `TEST_RESULTS.md`): 1774 PHP / 343 JS.
- **Tenancy:** tenant = `shops` row. `BelongsToTenant` trait adds `TenantScope` (`WHERE shop_id = Tenancy::id()`), **fail-closed** (`shop_id = 0` when no tenant resolves) and auto-stamps `shop_id` on create. `App\Support\Tenancy` resolves the tenant from the authenticated user, a branch override in session, or an explicit container binding. Branches are *separate `shops` rows* linked by `parent_shop_id`; `Customer` is the one exception, shared across a business via `BusinessScope`.
- **Auth/roles:** two guards — `web` (`users`, role `owner|staff`, JSON `permissions` array from `config/staff_permissions.php`) and `admin` (platform operator console, `Admin` model with roles). Permissions enforced by `perm:*` and `feature:*` route middleware; `Gate::before` grants the admin guard everything.
- **Feature flags / packages:** `features` + `shop_features` pivot, per-business-type defaults in `config/business_types.php`.
- **Subscriptions:** `CheckSubscriptionActive` gate, `SubscriptionPayment`, bKash/Nagad/SSLCommerz drivers, ambassadors/commissions.
- **Money writes:** `DB::transaction` + `lockForUpdate`, `client_uuid` idempotency on `Sale` (offline replay safe).
- **Background work:** no queue daemon; everything rides one per-minute `schedule:run` cron (shared-hosting constraint — `exec()` disabled, so backups use pure-PHP `ifsnop/mysqldump-php`).
- **Hardware:** browser print + Android helper for Bluetooth label printers; hardware keyboard-wedge scanner composable; camera scanner (html5-qrcode); OCR (tesseract.js).
- **Mobile:** Android TWA shell wrapping `pos.zaylotix.com`.

### Things the brief assumes that are **not true** of this codebase

1. **There is no accounting engine.** No journal, ledger, chart-of-accounts, or trial-balance code exists (`grep -ri 'journal|chart_of_accounts|general_ledger|trial_balance' app/` → 0 matches). `AccountsController` computes "assets/liabilities" from running balance columns on `shops` (`cash_balance`, `bank_balance`, `capital`) plus summed `customers.due` / `suppliers.payable`. **Module 13 is a new build, not an adaptation.** Running-balance columns are also a correctness risk for a gold ledger; they will not be carried forward.
2. **The audit log is append-only by convention only.** `ActivityLog` merely sets `UPDATED_AT = null`; nothing prevents `update()`/`delete()` or direct SQL. "Immutable" (Module 15) needs real enforcement.
3. **Branches are separate tenants**, not a dimension inside one tenant. That is the opposite of what gold/money dues, mortgages, karigar balances and consolidated accounting need (see decision D1).
4. **No decimal-weight / purity / rate-snapshot concept exists.** Product/Sale model a generic quantity × price line. Jewellery needs a new item/invoice domain, not a re-skin.

---

## 2. Data vs configuration vs code — classification

### 2a. Actual business data found inside the repo (all removed from the project)

| Item | What it is | Disposition |
|---|---|---|
| `byapari` (root, 299,008 B) | SQLite dev DB: 7 shops, 7 users (password hashes), 11 customers, 16 products, 5 sales | Quarantine |
| `database/database.sqlite` | near-twin of the above: same size, schema and row counts, but **different SHA-256** (not byte-identical) | Quarantine |
| `storage/app/private/backups/*` (4 files) | **Full SQL dumps of the original POS** (`byapari-*.sql`, `zaylotix-pos-2026-07-31/08-01.sql`, one `.sqlite`) | Quarantine |
| `storage/app/private/demo-pool-contamination-*.csv` (20) | product exports from a real client shop | Quarantine |
| `storage/app/public/{shop-logos,platform,product-photos}` | 2 shop logos, 1 platform image, 25 demo product photos | Quarantine |
| `storage/logs/*` (9 files, ~1.9 MB) | application logs — may contain customer PII | Quarantine |
| `storage/framework/cache` (2,427 files, ~47 MB) | file cache | Delete (regenerable) |
| `public/downloads/*.apk` | POS + printer-helper APKs | Quarantine |
| `android/` (459 files) | TWA shell for `pos.zaylotix.com`, incl. signed `.apk`/`.aab` and Gradle build output. No keystore file found. | Quarantine; regenerate a new TWA (new package id/host) later |
| `public/build/` | compiled assets of the old UI | Delete (rebuilt) |
| `.phpunit.result.cache` | test cache | Delete |
| `Zaylotix Home.html` (1.1 MB) | marketing landing page of the POS product | Quarantine |
| Root `*_AUDIT.md`, `QA_REPORT.md`, `BUG_REPORT.md`, `FIX_LOG.md`, `CHANGELOG.md`, old `README.md` (16 files), `docs/*.md` (17 files), `docs/import/*` (a real client's product-entry `.xlsx` + logo) | POS history incl. real client names (Baby Park, SEAMAN, Global Touch) | Quarantine (`legacy_docs/`). Lessons worth keeping (hosting constraints: no `exec()`, cron-driven scheduler, pure-PHP dump) are already captured in `02_LOCAL_SETUP.md` / this document. |

Quarantine = moved to a folder **outside** the project, not deleted, so nothing irreversible happens while there is no VCS here. The owner should delete the quarantine folder after confirming they hold the originals.

### 2b. Client/vertical-specific code (hard-coded names/behaviour)

835 occurrences of `Baby Park|SEAMAN|Global Touch` across 334 files (commands, controllers, models, Vue, **~130 tests**, migrations, seeders). The bulk lives in modules that are being removed anyway (articles, variants, clothing, online business, setup commands).

### 2c. Configuration vs code

- Config to keep & rewrite: `config/app.php`, `auth.php`, `backup.php`, `cache.php`, `database.php`, `filesystems.php`, `logging.php`, `mail.php`, `queue.php`, `services.php`, `session.php`, `staff_permissions.php` (rewrite for jewellery), `seeding.php` (replace).
- Config to remove: `business_types.php` (grocery/pharmacy/restaurant/clothing templates), `pos.php` (catalog-size limits for a 1,500-SKU retail POS).

---

## 3. Unnecessary modules (to remove)

Removed together with their routes, controllers, models, pages, commands, features, permissions, tests and migrations.

| Cluster | Components |
|---|---|
| Restaurant | `RestaurantTable`, `TableOrder(Item)`, `Reservation`, `WorkPeriod`(shifts — re-evaluate), KDS/CDS controllers, `Ingredient`, `Preparation(Item)`, `ProductRecipe`, `IngredientConsumption` |
| Pharmacy | `MedicineCatalog(+Seeder)`, prescription/generic-name/shelf fields |
| Clothing / article system | `Article*`, `ProductVariant`, `SizeSet`, `Season`, `ColorBarcode*`, `Brand`, `SizeGroupPricing`, `CatalogSync`, `ShopCloner`, shared-stock-pool, `ArticleSeriesCounter`, `Clothing/Pos.vue` |
| Online selling / couriers | `OnlineOrder`, `SalesChannel`, `ChannelProductPrice`, `Courier(+Settlement)`, `ExpenseChannelSplit`, ads, online-profit |
| Rentals, service tickets, quotations, dead stock, estimator (OCR), serials, price tiers/wholesale tiers, promotions/campaigns/loyalty-points (re-evaluate loyalty for CRM later) |
| Client/demo setup | `SetupBabyPark`, `SetupSeamanShop`, `SetupGlobalTouch`, `SetupDemo*`, `ImportSeamanProducts`, `CloneShopForDemo`, `Shops*FillDemo*`, `ResetDemoPasswords`, all `Articles*/Products*/Variants*/Returns*Preflight` repair commands (~55 of 70 commands) |
| Generic retail core (replaced, not patched) | `Product`, `ProductBatch`, `ProductUnit`, `Sale`, `SaleItem`, `SalePayment`, `SalesReturn`, `Purchase`, `Damage`, `StockCount`, `HeldCart`, `Unit`, `ProductCategory` → replaced by the jewellery item / invoice / stock-audit domain |
| Landing / public catalog / ratings / Android-TWA promo pages | `Landing/*`, `Public/Catalog`, `Rate.vue`, `SaleRating` |

## 4. Reusable modules (keep, refactor where noted)

| Keep | Notes |
|---|---|
| `Tenancy`, `BelongsToTenant`, `TenantScope`, policies pattern | **Refactor** to business-level tenant + `branch_id` dimension (D1). Fail-closed behaviour is correct and kept. |
| Auth (Breeze/Sanctum), login throttling, session hardening | Keep. Rename roles/permissions (D5). |
| Admin (platform) console: shops, admins, impersonation, subscriptions, system health, activity log, features | Keep; remove POS-specific pages. |
| Subscription gate + payment gateways (bKash/Nagad/SSLCommerz) | Keep for SaaS billing. |
| Notifications, `WhatsappCloudApi`, WhatsApp templates/bulk | Keep (authorized-provider messaging). |
| `BackupDatabase` (pure-PHP dump), `ShopBackup` | Keep; add restore verification. |
| `Expense`, `ExpenseCategory`, `CashTransaction` | Keep as inputs to the new ledger (will post journals). |
| `Employee`, `Attendance`, `SalaryAdvance/Payment`, `Payroll` | Keep (shop staff payroll). |
| `Partner(+Transaction)` | Keep (owner/partner capital). |
| `Customer`, `Supplier`, `Payment` | **Refactor**: move off `due`/`advance_balance` running columns onto ledgers. |
| Vue shell: `AppLayout`, `useI18n`, `useTheme`, `useNavItems`, `Toast`, `Sheet`, `Pagination`, `usePermissions` | Keep; rebuild nav for jewellery. |
| Hardware JS: `useHardwareScanner`, `scannerBuffer`, `bluetoothPrintShare`, thermal label canvas, `barcodeFit`, offline queue/db | Keep as a base; **UNVERIFIED on real devices** — documented as such in Phase 11. |
| PDF/Excel: `dompdf`, `mpdf`, `maatwebsite/excel` | Keep for invoices/reports/export. |
| `SeedGuard` (refuses weak/default passwords in production) | Keep and extend into the installer. |

---

## 5. Database separation plan

| Step | State |
|---|---|
| Dedicated DB `zaylotix_jewellery`, utf8mb4 | **Done** |
| Dedicated least-privilege DB user (only that schema) | **Done**, cross-DB read denial verified |
| New `APP_KEY` | **Done** |
| Code-level guard: refuse to boot/migrate/seed against any non-allow-listed DB name; hard-deny list (`byapari`, `zaylotix`, `zaylotix_crm`, `zaylotix_qa`, …) | Phase 1 (this session) |
| Destructive artisan commands (`migrate:fresh`, `db:wipe`, `migrate:reset/rollback`) re-verify the connection's actual `DATABASE()` at run time, not just config | Phase 1 |
| Tests run on `sqlite :memory:` only (`phpunit.xml`), never MySQL | Already true; asserted by a test |
| `.env.example` / `.env.production.example` carry no real DB name/credentials | Phase 1 |
| Fresh baseline migrations (no inherited POS ALTER history) | Phase 2 |
| No seeder creates shops/customers/stock; only `zaylotix:install` creates system config + one admin from an explicit prompt/env with a strong-password check | Phase 1/2 |

## 6. New jewellery schema plan (summary)

Conventions: every tenant table has `shop_id` (tenant, FK, indexed) and, where transactional, `branch_id`; money = `DECIMAL(16,2)` (BDT); **weights = `DECIMAL(16,5)` grams**; purity as `DECIMAL(6,3)` percent-of-24K; no floats anywhere; soft-delete only for master data, **never** for financial rows (reversal entries instead).

Why 5 decimals: 1 bhori = 11.664 g → 1 ana = 0.729 g → 1 ratti = 0.1215 g → 1 point = **0.01215 g**. Every bhori/ana/ratti/point quantity is therefore exactly representable at 5 decimals — no rounding drift when converting.

| Module | Core tables |
|---|---|
| Platform/tenant | `shops` (business), `branches`, `users`, `roles`, `permissions`, `role_permission`, `user_role`, `user_branch`, `settings` (key/value per shop), `admins`, `features`, `shop_features`, `subscription_payments` |
| Audit | `audit_logs` (append-only, hash-chained, DB triggers on MySQL) |
| Rates | `metals`, `purities` (22K/21K/18K/Traditional/custom), `gold_rates` (shop, purity, rate_per_bhori, source, source_url, effective_at, approved_by/at, status), `rate_alerts` |
| Master | `customers`, `suppliers`, `karigars`, `item_categories`, `payment_methods` |
| Inventory | `items` (SKU, barcode, design_no, gross/stone/net/fine weights, purity, cost, price, branch, status), `item_images`, `stock_movements`, `stock_audits`, `stock_audit_lines`, `branch_transfers`, `weight_adjustments` (approval-based) |
| Sales/POS | `invoices`, `invoice_lines` (weight, purity, rate **snapshot**, making, wastage, stone, VAT snapshot), `invoice_payments`, `installment_plans`, `installments`, `advance_bookings` |
| Old gold | `old_gold_transactions` (type = purchase\|exchange), `old_gold_lines`, `attachments` |
| Ledgers | `customer_money_ledger`, `customer_gold_ledger` (fine grams in/out) |
| Mortgage | `mortgages`, `mortgage_items`, `mortgage_schedule`, `mortgage_payments` (principal/interest separate), `mortgage_events` (renew/extend/redeem), `interest_policies` |
| Karigar | `karigars`, `gold_issues`, `gold_receipts`, `work_orders`, `work_order_stages`, `wastage_policies`, `refining_batches`, `karigar_gold_ledger`, `karigar_money_ledger` |
| Custom orders | `custom_orders`, `custom_order_payments` |
| Accounting | `accounts` (chart), `journals`, `journal_lines` (money), `gold_journal_lines` (fine grams), `fiscal_periods`, reversal link on `journals.reversed_by_id` |
| Khata | `cash_books`, `bank_accounts`, daily summaries are *derived* from journals, never stored as truth |
| CRM | `customer_events` (birthday/anniversary), `halkhata_runs`, `message_logs` |
| Integrations | `devices` (scale/printer/scanner profiles), `integration_credentials` (encrypted) |
| Offline | `sync_batches`, `client_uuid` unique on every offline-writable table |

## 7. Key technical decisions

- **D1 — Tenant is the business; branch is a dimension.** *(AMENDED — see §10.1; the plan below is what was first proposed, the build keeps the inherited branch rows.)* One `shops` row = one jewellery business. `branches` table; transactional tables carry `branch_id`; user→branch access list. Removes `parent_shop_id`, `BusinessScope`, `ShopCloner`, `CatalogSync`, `billing_follows_parent`. Isolation boundary = `shop_id`, enforced by the existing fail-closed `TenantScope`. Branch filtering is an additional, explicit, permission-checked scope.
- **D2 — Exact arithmetic.** All weight/money/rate math through a `Decimal` helper on `bcmath` (extension present). Intermediate scale 10, round-half-up only at the final money step; rounding rule is a per-tenant setting.
- **D3 — Dual-unit double entry.** Money journals must balance in BDT; gold journals must balance in fine grams per transaction. Customer/karigar "gold due" is derived from `gold_journal_lines`, shown separately from money (Module 9 example: 2 bhori out, 1 back → 1 bhori due, exact).
- **D4 — Immutability.** Completed financial rows are never updated or deleted; corrections are reversing journals. `audit_logs` hash-chained + DB triggers (MySQL) + model guard (all drivers) + a `zaylotix:audit:verify` command.
- **D5 — Roles & permissions.** DB-backed `roles`/`permissions` per tenant (system roles seeded: Owner, Manager, Accountant, Salesperson, Cashier, Karigar; plus custom). Super Admin remains the separate `admin` guard. Sensitive actions (rate change, stock/weight adjustment, mortgage edit, discount, cancellation, ledger adjustment) require an explicit permission and write an audit row.
- **D6 — Rate snapshot.** Every invoice/purchase/mortgage line stores the rate, purity, making/VAT config used at that moment. Historical rows never read the live rate table.
- **D7 — Legal/tax values are configuration.** VAT/tax, mortgage interest ceilings/methods, rounding and document wording are tenant settings with *no defaults presented as legal advice*; flagged for review by a Bangladesh-qualified accountant/lawyer before production.
- **D8 — No false capability claims.** Offline POS, scales (USB/serial/Bluetooth), label/thermal printers, customer display, SMS/WhatsApp are reported as *implemented & tested*, *implemented, untested on hardware*, or *design only*. Nothing is called done until a test or a real-device check backs it.

## 8. Risks before / during cleanup

| # | Risk | Mitigation |
|---|---|---|
| R1 | Same MySQL server hosts the original and ~24 unrelated DBs; old `.env` used passwordless root | Scoped user + code-level guard + deny list (done / Phase 1) |
| R2 | **This directory is not a git repo** — deletions are not recoverable via VCS | Quarantine instead of delete; source snapshot before removing code; recommend `git init` + first commit by the owner |
| R3 | Core entities (`Product`, `Sale`, `Customer`, `Shop`) are tangled into reports, policies, nav, tests; naive deletion breaks the build | Remove one cluster at a time, run `route:list` + `php -l` + tests after each |
| R4 | ~1,774 existing tests are POS-coupled; deleting modules deletes coverage | Rebuild coverage per phase; keep infra tests (tenancy, auth, subscription, backup) |
| R5 | `Shop` has ~80 columns of POS settings; `shops` is referenced everywhere | Fresh `shops` baseline in Phase 2; migrate code references deliberately |
| R6 | Running-balance columns (`cash_balance`, `due`, …) can drift | Replace with journal-derived balances |
| R7 | **Dependency vulnerabilities.** `composer audit` on the inherited lockfile reported 12 packages with advisories, including a **critical** `laravel/framework` CVE (CVE-2026-114509, affects `>=12.0.0,<12.68.0`; the copy had 12.64.0) and *high* advisories for `maatwebsite/excel`, `phpoffice/phpspreadsheet`, `guzzlehttp/guzzle`, `league/commonmark`, `symfony/http-foundation`, `symfony/yaml`. The old project's own audit (2026-11-20) listed only one P2 — advisories published since. | **Remediated in Phase 1**: `composer update` of exactly those packages (framework → 12.74.0). Re-run `composer audit` + `npm audit` in every phase and in Phase 12. |
| R8 | Real client names/data in comments, docs, tests | Delete with owning modules; scan with grep as a Phase-1 exit check |
| R9 | BAJUS publishes rates but **no verified public API** is known to this audit | Manual + approval-based entry first; external API behind an interface, only added once a documented, authorized source is confirmed |
| R10 | Cannot test physical scales/printers/displays in this environment | Report as untested; ship driver interfaces + simulators + a hardware test checklist |
| R11 | Bangladesh tax/lending rules not verified here | D7 |
| R12 | Windows + XAMPP dev box: slow file ops, ZTS PHP | Use dedicated tools; no reliance on `exec()` |

## 9. Phase plan and exit criteria

Each phase ends with: migrations run on `zaylotix_jewellery`, relevant tests green, tenant-isolation tests green, DB integrity check, front-end build, written status in `docs/jewellery/STATUS.md`.

| Phase | Scope | Exit criteria |
|---|---|---|
| **1** | Audit; DB guard; quarantine data/artifacts; rebrand; remove client setup commands & demo seeders; `zaylotix:install` | App boots only on allowed DB; no old data in tree; brand tokens/names updated; baseline infra tests green |
| 2 | Remove vertical clusters; fresh baseline migrations; tenant+branch model; roles/permissions; audit log; settings | Clean `migrate` on empty DB; isolation test matrix green; immutability tests green |
| 3 | `Decimal`, weight/purity engine, gold-rate management & approval | Conversion + calc test matrix (bhori/ana/ratti/point/gram/mg × karat) green; rate snapshot test |
| 4 | Items/inventory, stock audit, transfers; POS & invoices (A4/thermal) | Invoice totals reproduce hand-computed fixtures; rate-change-doesn't-alter-history test |
| 5 | Old-gold purchase/exchange | Fine-weight/valuation fixtures; receipts |
| 6 | Customer gold + money ledgers | "2 bhori out, 1 back = 1 bhori due" and money/gold independence tests |
| 7 | Mortgage | Interest-method fixtures; principal/interest separation; no implicit compounding |
| 8 | Karigar & manufacturing | Weight reconciliation; wastage-limit alerts |
| 9 | Accounting engine + khata | Every posting balanced (money & gold); trial balance/BS/P&L reconcile; reversal tests |
| 10 | Reports + owner dashboard | Every figure traceable to a query; branch/date filters; export |
| 11 | Hardware / messaging | Driver interfaces + simulators; honest support matrix |
| 12 | Security, performance, production readiness | `composer/npm audit`, permission matrix tests, backup/restore drill, load numbers measured, offline claims only if tested |

---

## 10. As built — where the implementation differs from this plan

Written after Phases 1–3 so the plan above is not mistaken for the code. Each item says what changed and why.

### 10.1 D1 amended — branches stay as child `shops` rows (no `branches` table)

- **Built:** a main shop (`parent_shop_id` NULL) is the **tenant root**; a branch is a child `shops` row. `Tenancy::id()` is the acting branch, `Tenancy::shop()->businessRootId()` the business. Two fail-closed scopes: `TenantScope` (exactly the acting shop — stock, cash drawer) and `BusinessScope` (every shop of the business — customers, ledgers, rates, purities, audit log, staff). `parent_shop_id` is `RESTRICT` on delete (the inherited schema used `SET NULL`, which silently turned branches into independent businesses).
- **Why not the planned `branches` table:** the inherited scopes, subscription handling, impersonation and branch switcher already work and are tested; a second mechanism would have meant rewriting every scoped query before any jewellery feature existed. The isolation guarantee is the same: no business can read another's rows (`tests/Feature/Isolation/BusinessIsolationTest.php`).
- **Cost accepted:** a branch carries a copy of the shop columns (it needs its own unique phone) and `billing_follows_parent` stays.
- **Rule for every new table:** business-wide data uses `BelongsToBusiness` (stamps the business root, refuses to create without a tenant); branch-held data uses the tenant scope. Both fail closed (`shop_id = 0`).

### 10.2 Things that were planned differently

| Plan | As built |
|---|---|
| §5 "destructive artisan commands re-verify `DATABASE()` at run time" | The guard checks before the PDO is created **and** before every statement; verified with forced `DB_DATABASE=byapari`. A restricted MySQL user is the second layer. |
| §6 `roles` / `permissions` / `role_permission` tables (D5) | 46 permission keys in `config/staff_permissions.php`, stored per user as a list, with role **presets** in `config/staff_roles.php`. Owner-only areas (staff, audit log, subscription, WhatsApp) are not delegable. Tables can be added later if per-tenant custom roles are required. |
| §6 `settings` key/value table | per-shop `settings` JSON with dot-path reads; a branch inherits its main shop's settings; numeric settings are stored as strings so they stay exact. |
| §6 `audit_logs` "DB triggers on MySQL" | Triggers on MySQL **and** SQLite, a model guard, a SHA-256 chain per business and `zaylotix:audit:verify`. `meta` is stored as LONGTEXT so MySQL 8's JSON re-serialisation cannot break the hash. Limit: a DB user with DROP/TRUNCATE can still destroy it — run production with a restricted runtime user. |
| §6 `gold_rates` with approval | Append-only (columns frozen by trigger, status can move once, no delete). Owner entries are auto-approved; staff entries are pending when `rates.require_approval` is on (default) and need a **different** person. Effective times only move forward; a branch override wins only while it is the newest entry. |
| §4 "Keep: subscription gate, gateways, WhatsApp, notifications" | Kept as backend. The WhatsApp-credentials and subscription-renewal **pages** were not rebuilt and are not in the menu. The public landing page, self-sign-up, Play-Store link and per-business-type provisioning were removed (the platform administrator creates every business). |
| §3 "Landing / public catalog" | removed |
| Feature catalogue | **Starts empty**; a package such as `mortgage` is added in the change that ships its module (see `database/seeders/DatabaseSeeder.php`). |
| Business deletion | Allowed only for a **never-used** business. `config('zaylotix.history_tables')` lists every table whose rows must never be erased with their business (platform payments, audit log, rate book, and each jewellery ledger as it is built); any row there makes the business deactivate-only. `tests/Feature/Admin/AdminShopManagementTest.php` checks that every configured table and column exists. |
| Subscription dates | A subscription runs **through** its expiry date (`Shop::expiryHasPassed()`); the inherited code locked a business out at the start of that day. |

### 10.3 Verification approach added

- **Route-name check:** every `route('…')` and every nav route string in the JS must exist in `php artisan route:list` (a missing name makes Ziggy throw at render time and white-screens the page). Modules not yet built are listed in `resources/js/navigation.js` on purpose: an entry shows only when its route exists.
- **Page-render tests:** `resources/js/__tests__/pagesRender.test.js` server-renders the real admin pages; `appPagesFromControllerProps.test.js` renders the shop-app pages with the **real props** dumped from the controllers by `tests/Feature/Tools/DumpInertiaPropsTest.php`. Both fail on any Vue warning or `undefined`/`NaN`/`[object Object]` in the output. They are a proxy for opening the page in a browser, **not a replacement** — no visual review has been done.
- **Mutation checks:** for the safety guard, exact decimal rounding, the rate-approval rule and the subscription boundary, the check was reversed on purpose and the test confirmed to fail.
