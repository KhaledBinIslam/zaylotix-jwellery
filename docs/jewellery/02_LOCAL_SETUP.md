# Local setup

## 1. Create the dedicated database and a restricted user

Do **not** run the app as `root`, and do **not** reuse any other project's database. Create a database used only by this product and a MySQL user that can reach only that database. This is the second of two independent safety layers (the first is `DatabaseGuard` in code — see README).

Connect as an administrator (on XAMPP: `C:\xampp\mysql\bin\mysql.exe -u root`) and run, **choosing your own password**:

```sql
CREATE DATABASE IF NOT EXISTS `zaylotix_jewellery` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE USER IF NOT EXISTS 'zaylotix_jewellery'@'localhost'  IDENTIFIED BY '<choose-a-strong-password>';
CREATE USER IF NOT EXISTS 'zaylotix_jewellery'@'127.0.0.1'  IDENTIFIED BY '<choose-a-strong-password>';

GRANT ALL PRIVILEGES ON `zaylotix_jewellery`.* TO 'zaylotix_jewellery'@'localhost';
GRANT ALL PRIVILEGES ON `zaylotix_jewellery`.* TO 'zaylotix_jewellery'@'127.0.0.1';
FLUSH PRIVILEGES;
```

Verify the isolation (this must fail with `ERROR 1142 ... denied`, substituting any other database you host):

```bash
mysql -u zaylotix_jewellery -p -e "SELECT 1 FROM some_other_database.some_table LIMIT 1"
```

`.env`:

```
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=zaylotix_jewellery
DB_USERNAME=zaylotix_jewellery
DB_PASSWORD=<the password you chose>
```

### What `DatabaseGuard` accepts

| Database name | Allowed? |
|---|---|
| `zaylotix_jewellery` | yes |
| `zaylotix_jewellery_test`, `zaylotix_jewellery_ci_2` | yes |
| a name listed exactly in `ZAYLOTIX_DB_ALLOWLIST` (e.g. host-prefixed `u123_zjewel`) | yes |
| `:memory:` SQLite | yes (tests) |
| original POS databases, MySQL system schemas, `laravel`, `test`, empty | **never** (deny-list in code) |
| anything else that merely exists on the server | no (default deny) |

If you see `DatabaseSafetyException: Refusing to connect/run SQL …`, the guard is doing its job — check `DB_DATABASE`.

## 2. Install

```bash
composer install
php artisan key:generate
php artisan migrate
php artisan zaylotix:install
npm install
npm run build        # or: npm run dev
php artisan serve
```

`zaylotix:install` prompts for the first platform administrator and enforces a strong password (≥12 characters, mixed classes, no common words, no name/email). For unattended installs pass the *name* of an environment variable, never the password itself:

```bash
ZAYLOTIX_ADMIN_PASSWORD='…' php artisan zaylotix:install --name="Full Name" --email="you@example.com" --password-env=ZAYLOTIX_ADMIN_PASSWORD --force
```

It refuses to run if an administrator already exists.

## 3. Tests

Tests use in-memory SQLite (`phpunit.xml`) and never connect to MySQL.

```bash
php artisan test --compact
php artisan test tests/Unit/Safety tests/Feature/Safety tests/Unit/Security tests/Feature/InstallZaylotixTest.php
```

The whole PHP suite (about 1,400 tests) takes roughly a minute on the development machine; run a folder while iterating, e.g. `php artisan test tests/Feature/Rates`.

**JavaScript tests** — run them from **PowerShell** in the project folder (`npx vitest run`). From Git Bash the path is lower-cased (`d:/…`), Vite then loads two copies of Vitest and every file fails with *"Vitest failed to find the runner"* — that is not a real failure.

**Page render check** — to render the real Vue pages with the real controller props (catches a prop the server renamed that would leave a page blank):

```powershell
$env:INERTIA_FIXTURES = 'C:\inertia-props'   # any empty folder
php artisan test tests/Feature/Tools            # writes the page props as JSON
npx vitest run                                   # renders every page with them; fails on any Vue warning
```

Add every new shop-app page to `tests/Feature/Tools/*PropsTest.php` and its `resources/js/__tests__/*FromControllerProps.test.js` in the same change that creates the page.

## 4. Windows / XAMPP notes

- `php` lives at `C:\xampp\php\php.exe`; add it to `PATH` or call it by full path.
- The hosting target (shared hosting) disables `exec()/proc_open()`; backups therefore use the pure-PHP dumper (`ifsnop/mysqldump-php`) and the scheduler uses in-process `Artisan::call()` — keep it that way.
