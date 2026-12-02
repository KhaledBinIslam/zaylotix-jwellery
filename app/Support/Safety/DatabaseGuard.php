<?php

namespace App\Support\Safety;

use Illuminate\Database\Connection;

/**
 * Last line of defence against pointing this product at someone else's data.
 *
 * Zaylotix Jewellery ERP was created from a copy of the Zaylotix POS/ERP
 * codebase, and a developer machine commonly hosts the original POS database
 * (and many unrelated ones) on the very same MySQL server. One stale `.env`
 * line plus `php artisan migrate:fresh` would wipe it. This guard makes that
 * impossible regardless of what `.env` says:
 *
 *  - DEFAULT DENY. A database is only usable if its name is explicitly
 *    approved: `zaylotix_jewellery` or `zaylotix_jewellery_<suffix>`, or an
 *    exact name listed in ZAYLOTIX_DB_ALLOWLIST (production hosts often force a
 *    provider prefix such as `u123_zjewel`).
 *  - HARD DENY LIST. Names of the original POS databases and MySQL system
 *    schemas are refused even if someone adds them to the allow-list. The
 *    list is a constant in code on purpose — it must not be loosenable via
 *    .env or config by a typo.
 *  - Enforced in `Connection::beforeExecuting`, which Laravel runs BEFORE the
 *    PDO connection is even established, so no socket is opened and no SQL is
 *    sent to a refused database. Installed through driver resolvers so it
 *    covers every connection (default, queue, session, cache, custom).
 *
 * The allow/deny decision is a pure function (evaluate()) so it is exhaustively
 * unit-tested without touching any database.
 */
final class DatabaseGuard
{
    /**
     * Never usable, whatever the allow-list says. Lower-case.
     * (The first group is the original product's databases; the second is
     * MySQL/MariaDB system schemas and framework defaults that mean "somebody
     * forgot to set DB_DATABASE".)
     */
    public const DENIED = [
        'byapari', 'zaylotix', 'zaylotix_pos', 'zaylotix_crm', 'zaylotix_qa', 'zaylotix_demo', 'zaylotix_staging', 'zaylotix_prod',
        'mysql', 'information_schema', 'performance_schema', 'sys', 'test', 'phpmyadmin', 'laravel', 'homestead', 'forge',
    ];

    /** Approved naming scheme for development, CI and the default production name. */
    public const ALLOW_PATTERN = '/^zaylotix_jewellery(_[a-z0-9]+)*$/';

    /** @var array<string,true> connection fingerprints already verified in this process */
    private static array $verified = [];

    /**
     * @return array{0: bool, 1: string} [allowed, human-readable reason]
     */
    public static function evaluate(string $driver, ?string $database, array $extraAllowed = []): array
    {
        $driver = strtolower($driver);
        $name = strtolower(trim((string) $database));

        if ($driver === 'sqlite') {
            return $name === ':memory:'
                ? [true, 'in-memory SQLite (tests only; nothing persists)']
                : [false, "SQLite file databases are not supported by this product (got '{$database}'). Use MySQL/MariaDB, or :memory: for tests."];
        }

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return [false, "Database driver '{$driver}' is not supported by this product."];
        }

        if ($name === '') {
            return [false, 'No database name configured (DB_DATABASE is empty).'];
        }

        if (in_array($name, self::DENIED, true)) {
            return [false, "Database '{$name}' is on the permanent deny-list (original POS database or MySQL system schema)."];
        }

        if (preg_match(self::ALLOW_PATTERN, $name) === 1) {
            return [true, "'{$name}' matches the approved naming scheme."];
        }

        $extra = array_map(static fn ($n) => strtolower(trim((string) $n)), $extraAllowed);
        if ($extra !== [] && in_array($name, $extra, true)) {
            return [true, "'{$name}' is listed in ZAYLOTIX_DB_ALLOWLIST."];
        }

        return [false, "Database '{$name}' is not an approved Zaylotix Jewellery ERP database. "
            ."Approved: 'zaylotix_jewellery' or 'zaylotix_jewellery_<suffix>', or an exact name in ZAYLOTIX_DB_ALLOWLIST."];
    }

    /** Called by the connection hook before every statement; cheap after the first call per connection. */
    public static function assertConnection(Connection $connection): void
    {
        self::assert($connection->getDriverName(), $connection->getDatabaseName(), (string) $connection->getName());
    }

    /**
     * The single enforcement point. Runs both (a) before the PDO is created —
     * so nothing, not even a bare `getPdo()` / `db:show` / raw `->exec()`, can
     * open a socket to a refused database — and (b) before every statement.
     */
    public static function assert(string $driver, ?string $database, string $connectionName = ''): void
    {
        $fingerprint = strtolower($driver).'|'.strtolower((string) $database);

        if (isset(self::$verified[$fingerprint])) {
            return;
        }

        [$allowed, $reason] = self::evaluate($driver, $database, self::extraAllowedFromEnvironment());

        if (! $allowed) {
            throw new DatabaseSafetyException(
                "Refusing to connect/run SQL: {$reason}".($connectionName !== '' ? " (connection '{$connectionName}')" : '').'. '
                .'This is a safety guard — see docs/jewellery/01_AUDIT_AND_PLAN.md §5.'
            );
        }

        self::$verified[$fingerprint] = true;
    }

    /** Exact names an operator has explicitly approved for this deployment. */
    public static function extraAllowedFromEnvironment(): array
    {
        $raw = (string) (config('zaylotix.database.allowlist') ?? env('ZAYLOTIX_DB_ALLOWLIST', ''));

        return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn ($n) => $n !== ''));
    }

    /** Test helper: forget cached verdicts. */
    public static function reset(): void
    {
        self::$verified = [];
    }
}
