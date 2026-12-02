# Zaylotix Jewellery ERP

*Where Business Clicks* — a multi-tenant SaaS for jewellery shops, gold traders, gold-mortgage (bondhok) businesses and jewellery manufacturers in Bangladesh. Default language: Bangla. English available.

> **Status: under active transformation.** This codebase started as a copy of the Zaylotix POS/ERP and is being rebuilt phase by phase into a dedicated jewellery product. Read [docs/jewellery/STATUS.md](docs/jewellery/STATUS.md) for what is real, what is partial, and what is not started. Nothing is called "done" there without a test or a verified run behind it.

## Documents

| | |
|---|---|
| [01_AUDIT_AND_PLAN.md](docs/jewellery/01_AUDIT_AND_PLAN.md) | Repository audit, data cleanup, database separation, schema plan, risks, phase plan |
| [02_LOCAL_SETUP.md](docs/jewellery/02_LOCAL_SETUP.md) | Create the dedicated database + restricted user, install, run, test |
| [STATUS.md](docs/jewellery/STATUS.md) | Honest per-phase / per-module status |

## Quick start (local)

Requires PHP 8.2+ (with `bcmath`, `mbstring`, `pdo_mysql`, `intl`, `gd`, `zip`), Composer, Node 20+, MySQL/MariaDB.

```bash
composer install
cp .env.example .env
php artisan key:generate
# create the dedicated database and its restricted user — see docs/jewellery/02_LOCAL_SETUP.md
php artisan migrate
php artisan zaylotix:install        # creates the first platform administrator (strong password enforced)
npm install && npm run build
php artisan serve
```

There are **no seeded accounts, no demo shops, no default passwords**. A bare `php artisan db:seed` does nothing by design.

## Database safety (read this)

This product must never touch another project's database. Two independent layers enforce that:

1. **A restricted MySQL user** that can only access `zaylotix_jewellery` (never `root`).
2. **`App\Support\Safety\DatabaseGuard`** — the app refuses to open a connection or run any SQL unless the database is named `zaylotix_jewellery` or `zaylotix_jewellery_<suffix>` (or an exact name in `ZAYLOTIX_DB_ALLOWLIST`). A permanent deny-list covers the original POS databases and MySQL system schemas and cannot be overridden from `.env`. The test suite runs on in-memory SQLite and cannot reach MySQL.

## Tests

```bash
php artisan test --compact                     # PHP (in-memory SQLite)
php artisan test tests/Unit/Safety tests/Feature/Safety   # the database safety suite
npx vitest run                                 # JavaScript — run from PowerShell on Windows (see 02_LOCAL_SETUP.md)
```

The JavaScript suite also renders the real Vue pages with the real controller props (see "Page render check" in
[02_LOCAL_SETUP.md](docs/jewellery/02_LOCAL_SETUP.md)) so a renamed server prop cannot silently blank a screen.

## Brand

Zaylotix Emerald `#1FA463` · Zaylotix Orange `#F26A1B`
