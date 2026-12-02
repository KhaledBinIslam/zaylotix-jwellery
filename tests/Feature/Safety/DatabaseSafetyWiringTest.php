<?php

namespace Tests\Feature\Safety;

use App\Support\Safety\DatabaseGuard;
use App\Support\Safety\DatabaseSafetyException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Proves the guard is actually installed on real connections and fires BEFORE
 * any connection attempt.
 *
 * Every probe connection below targets 127.0.0.1:1, where nothing listens, with
 * a throw-away user. Even if the guard were broken, no database server would be
 * contacted and no data could be touched — the failure mode would simply be a
 * QueryException ("connection refused") instead of DatabaseSafetyException,
 * which these tests would catch.
 */
class DatabaseSafetyWiringTest extends TestCase
{
    private function probe(string $name, string $database): string
    {
        config(["database.connections.{$name}" => [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => '1',               // nothing listens here
            'database' => $database,
            'username' => 'guard_probe_nobody',
            'password' => 'not-a-real-password',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
        ]]);
        DB::purge($name);
        DatabaseGuard::reset();

        return $name;
    }

    public function test_the_test_suite_only_ever_uses_in_memory_sqlite(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    public static function forbidden(): array
    {
        return [
            'original POS database' => ['byapari'],
            'zaylotix production' => ['zaylotix'],
            'zaylotix crm' => ['zaylotix_crm'],
            'zaylotix qa' => ['zaylotix_qa'],
            'mysql system schema' => ['mysql'],
            'unrelated database on same server' => ['vishal_erp'],
        ];
    }

    #[DataProvider('forbidden')]
    public function test_a_connection_to_a_forbidden_database_is_refused_before_connecting(string $database): void
    {
        $name = $this->probe('guard_probe_forbidden', $database);

        $this->expectException(DatabaseSafetyException::class);

        DB::connection($name)->select('select 1');
    }

    #[DataProvider('forbidden')]
    public function test_even_a_bare_getpdo_is_refused_before_any_socket_is_opened(string $database): void
    {
        // Regression: `php artisan db:show` (and any code touching the PDO directly)
        // bypasses Connection::run(), so a statement-level hook alone is not enough.
        $name = $this->probe('guard_probe_pdo', $database);

        $this->expectException(DatabaseSafetyException::class);

        DB::connection($name)->getPdo();
    }

    public function test_destructive_statements_are_refused_too_not_just_selects(): void
    {
        $name = $this->probe('guard_probe_destructive', 'byapari');

        foreach ([
            fn () => DB::connection($name)->statement('drop table sales'),
            fn () => DB::connection($name)->unprepared('truncate table customers'),
            fn () => DB::connection($name)->table('users')->delete(),
            fn () => DB::connection($name)->getSchemaBuilder()->dropAllTables(),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A destructive operation against a forbidden database was not refused.');
            } catch (DatabaseSafetyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_approved_database_name_passes_the_guard(): void
    {
        $name = $this->probe('guard_probe_allowed', 'zaylotix_jewellery');

        try {
            DB::connection($name)->select('select 1');
            $this->fail('Port 1 should not accept connections.');
        } catch (DatabaseSafetyException $e) {
            $this->fail('Guard wrongly refused the approved database: '.$e->getMessage());
        } catch (QueryException) {
            // expected: the guard let it through and the (unreachable) server refused
            $this->addToAssertionCount(1);
        }
    }

    public function test_the_refusal_message_names_the_database_and_never_leaks_credentials(): void
    {
        $name = $this->probe('guard_probe_message', 'byapari');

        try {
            DB::connection($name)->select('select 1');
            $this->fail('expected refusal');
        } catch (DatabaseSafetyException $e) {
            $this->assertStringContainsString('byapari', $e->getMessage());
            $this->assertStringNotContainsString('not-a-real-password', $e->getMessage());
            $this->assertStringNotContainsString('guard_probe_nobody', $e->getMessage());
        }
    }
}
