<?php

namespace App\Providers;

use App\Support\Safety\DatabaseGuard;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\ServiceProvider;

/**
 * Installs DatabaseGuard on every database connection this app can open, at
 * two levels:
 *
 *  1. The lazy PDO factory is wrapped, so the guard runs BEFORE any socket is
 *     opened — covers `getPdo()`, `db:show`, reconnects, and any code that
 *     talks to the PDO directly instead of through the query builder.
 *  2. `beforeExecuting` runs before every statement the connection executes.
 *
 * Done in register() (not boot()) via Connection::resolverFor() so the guard
 * exists before ANY provider, session handler, cache store or queue worker can
 * resolve a connection. Drivers other than mysql/mariadb/sqlite get no
 * resolver here; DatabaseGuard::evaluate() rejects them if they are ever used.
 *
 * Known limit (documented, not hidden): code that builds its OWN PDO/DSN
 * outside Laravel's connection factory is invisible to this hook and must call
 * DatabaseGuard::assert() itself — see BackupDatabase.
 */
class DatabaseSafetyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach (['mysql' => MySqlConnection::class, 'mariadb' => MariaDbConnection::class, 'sqlite' => SQLiteConnection::class] as $driver => $class) {
            Connection::resolverFor($driver, static function ($pdo, $database, $prefix, $config) use ($class, $driver) {
                $name = (string) ($config['name'] ?? '');

                if ($pdo instanceof Closure) {
                    $factory = $pdo;
                    $pdo = static function () use ($factory, $driver, $database, $name) {
                        DatabaseGuard::assert($driver, $database, $name);

                        return $factory();
                    };
                }

                /** @var Connection $connection */
                $connection = new $class($pdo, $database, $prefix, $config);

                $connection->beforeExecuting(static function ($query, $bindings, Connection $conn): void {
                    DatabaseGuard::assertConnection($conn);
                });

                return $connection;
            });
        }
    }
}
