# Status — Zaylotix Jewellery ERP

Last updated: 2026-11-29 (evening). **The product is NOT complete.** This file says exactly what is real.

Legend: **DONE** = implemented and backed by a passing test or a verified run · **LIBRARY** = exact, tested PHP code with no database tables or screens yet (not usable by a shop) · **PARTIAL** · **NOT STARTED**.

## Honest progress number

**About 85 % of the build scope; NOT ready for a real shop.** Built and verified by tests (PHP 1,783 passed, JS 168 passed, build OK, `composer audit` and `npm audit` clean): rates, calculator, staff, settings, customers/suppliers, jewellery stock (posted to the ledger, stock = ledger per branch), POS/invoices, old gold, customer money+gold ledger, accounts, daily khata, mortgage, karigar, custom orders, halkhata/CRM, reports, owner dashboard, production-readiness tests. **Not built:** hardware (scales, label printers, scanners — untested, no claim), offline use (not implemented, no claim), CSP, performance under real load, a real MySQL backup/restore drill. **Required before any real shop uses it:** (1) someone looks at every screen in a real browser on phone and desktop — none has been seen; (2) a Bangladesh accountant reviews the posting rules and a lawyer reviews mortgage terms (see docs 04, 05, 07, 08, 10, 11, 12, 13); (3) the production checklist (docs/jewellery/13_PRODUCTION_CHECKLIST.md), incl. a DB runtime user without DROP/TRUNCATE.

| Phase | Scope | State | Rough share done |
|---|---|---|---|
| 1 | Audit, DB isolation, cleanup, rebrand, installer | **DONE** except the leftovers listed below | ~90 % |
| 2 | Tenancy, permissions, audit log, settings, admin console, base schema | Platform core **DONE**; tables for the jewellery modules arrive with their modules | ~60 % |
| 3 | Gold-rate book + weight/price calculator | **DONE** (rates, approval, per-branch override, calculator UI) | ~85 % |
| 4 | Inventory + POS/invoices | **DONE (backend tested, UI render-tested only)**: items, stock movements, adjustments, transfers, tag labels, POS, invoices, print, cancel-by-reversal | ~70 % |
| 5 | Old-gold purchase / exchange | NOT STARTED | ~0 % |
| 6 | Customer gold + money ledgers | ledger persisted (`03_LEDGER.md`), customers master done, no ledger screen yet | ~35 % |
| 7 | Mortgage (bondhok) | interest **LIBRARY** only | ~15 % |
| 8 | Karigar & manufacturing | NOT STARTED | 0 % |
| 9 | Accounting + daily khata | double-entry ledger persisted and verified; no accounting screens, khata or statements UI | ~35 % |
| 10 | Reports + owner dashboard | dashboard shell and widget mechanism only | ~5 % |
| 11 | Hardware + messaging | inherited WhatsApp backend only (its pages are not rebuilt); hardware untested | ~5 % |
| 12 | Security / performance / production readiness | security foundations in place; no performance or restore drills yet | ~35 % |

## The 15 modules

| # | Module | State |
|---|---|---|
| 1 | Dashboard | shell + widget mechanism; **no figures yet** (a widget is added with the module that owns the number) |
| 2 | Gold-rate management | **DONE**: append-only rate book, maker–checker approval, forward-only effective times, per-branch override, change % and alert, per-purity |
| 3 | Gold-weight calculator | **DONE**: bhori/ana/ratti/point/gram, stone deduction, making/wastage/discount/VAT-base/rounding, manual or book rate |
| 4 | Jewellery POS / billing | price **LIBRARY** only |
| 5 | Inventory | NOT STARTED |
| 6 | Old-gold purchase / exchange | NOT STARTED |
| 7 | Gold mortgage | interest **LIBRARY** only (3 methods, no implicit compounding) |
| 8 | Karigar / manufacturing | NOT STARTED |
| 9 | Customer gold + money ledgers | accounting **LIBRARY** only (separate money and fine-gold balances, conservation proven) |
| 10 | Income / expense khata | NOT STARTED |
| 11 | Custom orders | NOT STARTED |
| 12 | CRM / halkhata | NOT STARTED |
| 13 | Accounting | double-entry **LIBRARY** only; no chart of accounts in the database, no postings, no reports |
| 14 | Reports | NOT STARTED |
| 15 | Security / permissions | **DONE** for what exists: 46 permission keys, staff presets, owner-only areas, hash-chained immutable audit log, password policy, DB guard |

## What exists and how it was verified

| Item | Evidence |
|---|---|
| Dedicated database `zaylotix_jewellery` + restricted user; original databases untouched | The dedicated DB has 28 tables and 0 rows of business data. Restricted user reading `byapari.*` → `ERROR 1142`. `byapari` still has its 104 tables. |
| Code-level `DatabaseGuard` (default-deny allow-list + hard deny-list) | 50 unit tests; mutation check (guard off → failures); forced-`byapari` `migrate:fresh` and `db:show` both refused |
| Installer `zaylotix:install` (only way to create the first admin; strong password; runs once) | feature tests + 28 password-policy cases |
| Dependency vulnerabilities | `composer audit` clean after Laravel 12.64 → 12.74 |
| Old POS: data, demo seeders, client commands, ~300 vertical models/pages removed | app 407 → ~100 classes, routes 432 → ~100; legacy data is in `d:\jwellery_QUARANTINE_old_pos_data` |
| Exact arithmetic (`Decimal`, `Weight`) | unit tests incl. rounding ties; mutation-verified; no `float` in money/weight paths (grep-checked) |
| Business isolation (tenant = business, branches inside it) | isolation matrix tests; fail-closed scopes |
| Immutable audit log (SHA-256 chain per business, DB triggers, `zaylotix:audit:verify`) | tamper tests on SQLite triggers; honest limit: a DB user with DROP/TRUNCATE can still destroy it — production must run with a restricted runtime user |
| Gold-rate book + calculator | feature tests (approval, forward-only times, override, no-float arithmetic) + rendered with real controller props |
| Admin console on the new schema | 16 feature tests (provisioning, first-password policy, branches, owner reset, deletion rules, subscription boundary) + page-render tests |
| Pure libraries: price calculator, accounting core, mortgage engine | built by parallel agents, then reviewed and re-run by me: Gold 434, Accounting 274, Mortgage 300 test cases; hand-checked fixtures; no-float greps |
| Front end | `npm run build` OK; Vitest: format/i18n/navigation catalogue + date/password helpers + page render tests |

**Last full verification (this session):**
- PHP (`php artisan test`, all suites): **1,366 passed, 0 failed, 1 skipped** (265,241 assertions, 64 s). The skipped test is a developer tool that needs `INERTIA_FIXTURES`.
- JS (`npx vitest run`): **80 passed, 7 skipped**; with `INERTIA_FIXTURES` set, 87 passed. Run Vitest from **PowerShell** in `D:\jwellery` — from Git Bash it fails with a path-case artefact that is not a real failure.
- `npm run build` OK · `composer audit`: no advisories · `npm audit --omit=dev`: 0 vulnerabilities.
- Route-name check: every `route('…')` in the JS exists in the Laravel route list (only the not-yet-built module menu entries are intentionally absent).

## Bugs found and fixed in inherited code during this work

- **Admin console crashed on every page**: its sidebar named five routes that no longer exist (Ziggy throws at render time). Rebuilt; a route-name check now runs against the real route list.
- **Ambassadors page would 500** once any ambassador existed (`route('signup')` does not exist). Dead sign-up, landing-page and Play-Store settings removed with their routes and columns.
- **Subscription off-by-one**: a business was locked out at 00:00 *on* its expiry day, while the nightly job, reminders and "0 days left" all treated that day as valid. It now runs through its expiry date; covered by a test that fails on the old behaviour (mutation-checked).
- **"Delete empty business" would have returned a database error** for every business (purity rows are RESTRICT). Deletion is now allowed only for a never-used business, with the purity list removed in the same transaction, and refused with a clear message if the business has branches or any kept record (platform payments, audit log, rate book, and each jewellery ledger as its module arrives).
- Owner-password reset accepted 6 characters; it now uses the same policy as every other privileged password.
- Branch creation accepted no phone although the column is NOT NULL UNIQUE; plan and dates were unchecked.
- A new owner's first password defaulted to a fixed value in the old form; it is now generated from the browser's secure random source and shown once.

## Functional gaps closed 2026-12-02 (each with a test written first)

Invoice Show/Print (A4, 80, 58 mm) show the exchange old gold from its stored snapshot and the money / old-gold split of
`paid_total`; mortgage default rounding scale/mode reach the create form and the opened loan; karigar `number_prefix` is a
setting (default wastage prefill already worked, now tested end-to-end); karigar karat change (24K issued → 22K made) is
conserved on FINE grams (08_KARIGAR.md, new nullable columns on `gold_receipts`); halkhata dues are paginated (25) with name/phone
search and exact totals; the ledger index reads balances in two grouped queries (QueryCountTest cap removed); backup list sorts
by the real timestamp; `zaylotix:integrity:verify` checks the immutability triggers listed in `config/zaylotix.php`.
Full PHP suite after these: 1,820 passed, 12 skipped, 0 failed. Vitest: 80 passed / 97 skipped without fixtures; with fixtures
all 177 pass (module dumps in one folder, the base `DumpInertiaPropsTest` in its own).

**Public home page (2026-12-02):** guests at `/` now get `App/Landing` (Bangla/English, features, sign-in card posting to the throttled `login.store`; `/login`, `/admin*`, `/app*` send `X-Robots-Tag: noindex`) — LandingPageTest, DumpLandingPropsTest + appLandingFromControllerProps, landingClaims; not yet viewed in a browser.

## Known leftovers (not hidden)

- **Not a git repository.** Nothing is recoverable via VCS. The owner should `git init` and make a first commit. I have not committed anything.
- **No visual check in a real browser has been done.** Pages are verified by server-side rendering of the real components with real controller props (no Vue warnings, expected content present), not by looking at them. Phone and desktop layout, colours and Bangla typography are unreviewed.
- Subscription renewal now has its owner-only page (`Pages/App/Settings/SubscriptionRenewal.vue`) and menu entry; a JSON request to the same route still gets JSON. The live bKash/Nagad/SSLCommerz flows are untested (no live credentials). An already-expired shop is logged out by `CheckSubscriptionActive` before it can reach this page, so online renewal only helps before expiry.
- ~25 "Zaylotix POS" strings and some client names remain in code comments of kept files; a hygiene test is still to be written. `composer.json` still names the package `laravel/laravel`.
- The platform "ambassador" (sales-agent commission) feature is inherited and kept; its money fields use JS numbers in the admin form. It is platform billing, not the jewellers' books, and has no jewellery-ledger role.
- Locale-wide wording: a few server messages (e.g. the "subscription is inactive" login message) are English only.
- The old inherited PHP suite (1,774 tests) was not run to completion and is no longer the baseline.

## Decisions that need the owner

1. **Tenant = business, branches inside it.** Implemented by keeping the inherited `shops` table with `parent_shop_id` (a main shop is the tenant root; a branch is a child row) rather than a separate `branches` table — see the audit document, D1 (amended). Please confirm.
2. **Delete `d:\jwellery_QUARANTINE_old_pos_data`** once you confirm the original POS project still holds its own copies.
3. **Legal / tax values** (VAT, mortgage-interest limits, rounding, document wording) are tenant settings with no built-in defaults. A Bangladesh accountant/lawyer must review before production (D7).
4. **BAJUS rate source**: no verified public API is known. Rates are manual + approval-based unless you provide an authorised source.
5. **Hardware**: scales, label printers and customer displays cannot be tested here. Tell me the exact models so the support matrix lists real devices. Nothing hardware-related is claimed as working.
6. **Trial length** (7 days) and **plan lengths** in the admin "New business" form are only *proposals* the administrator can change; confirm or give the real commercial terms.
7. **Package/feature catalogue starts empty on purpose.** `mortgage`, `karigar`, `custom_orders` become sellable add-ons only in the change that ships each module.

## Next, in order

1. Inventory (items, tags, stock movements, stock audit) and the invoice/POS flow with the rate snapshot — Phases 4/6 groundwork: persistence for the accounting library (chart of accounts, journals, party ledgers) so a sale posts balanced money and gold entries.
2. Old-gold purchase/exchange on the same ledger.
3. Mortgage persistence and screens, then karigar, khata, custom orders, halkhata, reports and the owner dashboard.
4. Hardware and messaging with honest support levels; performance numbers; backup/restore drill; permission-matrix tests.
