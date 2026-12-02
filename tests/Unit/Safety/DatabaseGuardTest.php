<?php

namespace Tests\Unit\Safety;

use App\Support\Safety\DatabaseGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pure decision-table tests for the database safety guard. No database is
 * touched: DatabaseGuard::evaluate() is a pure function by design.
 */
class DatabaseGuardTest extends TestCase
{
    public static function allowed(): array
    {
        return [
            'default dev name' => ['mysql', 'zaylotix_jewellery'],
            'mariadb driver' => ['mariadb', 'zaylotix_jewellery'],
            'case-insensitive' => ['mysql', 'ZAYLOTIX_JEWELLERY'],
            'test suffix' => ['mysql', 'zaylotix_jewellery_test'],
            'ci suffix with digits' => ['mysql', 'zaylotix_jewellery_ci_2'],
            'in-memory sqlite (tests)' => ['sqlite', ':memory:'],
        ];
    }

    #[DataProvider('allowed')]
    public function test_approved_databases_are_allowed(string $driver, string $database): void
    {
        [$ok, $reason] = DatabaseGuard::evaluate($driver, $database);

        $this->assertTrue($ok, $reason);
    }

    public static function denied(): array
    {
        return [
            // the original product's databases — the whole reason this guard exists
            'original POS db' => ['mysql', 'byapari'],
            'original POS db, upper-case' => ['mysql', 'BYAPARI'],
            'original POS db, padded' => ['mysql', '  byapari '],
            'zaylotix prod' => ['mysql', 'zaylotix'],
            'zaylotix pos' => ['mysql', 'zaylotix_pos'],
            'zaylotix crm' => ['mysql', 'zaylotix_crm'],
            'zaylotix qa' => ['mysql', 'zaylotix_qa'],
            // system schemas / "forgot to set DB_DATABASE" defaults
            'mysql system' => ['mysql', 'mysql'],
            'information_schema' => ['mysql', 'information_schema'],
            'performance_schema' => ['mysql', 'performance_schema'],
            'framework default' => ['mysql', 'laravel'],
            'xampp test db' => ['mysql', 'test'],
            // empty / missing
            'empty' => ['mysql', ''],
            'null' => ['mysql', null],
            // unrelated databases that merely live on the same server (default deny)
            'unrelated app db' => ['mysql', 'vishal_erp'],
            'unrelated app db 2' => ['mysql', '6glam'],
            // near-misses of the approved pattern must NOT slip through
            'plural typo' => ['mysql', 'zaylotix_jewellerys'],
            'trailing underscore' => ['mysql', 'zaylotix_jewellery_'],
            'hyphen suffix' => ['mysql', 'zaylotix_jewellery-prod'],
            'sql smuggling' => ['mysql', 'zaylotix_jewellery;drop'],
            'prefix-only' => ['mysql', 'zaylotix_jewel'],
            // unsupported drivers / sqlite files
            'sqlite file' => ['sqlite', 'database/database.sqlite'],
            'sqlite old dev file' => ['sqlite', 'byapari'],
            'pgsql' => ['pgsql', 'zaylotix_jewellery'],
            'sqlsrv' => ['sqlsrv', 'zaylotix_jewellery'],
        ];
    }

    #[DataProvider('denied')]
    public function test_everything_else_is_refused(string $driver, ?string $database): void
    {
        [$ok, $reason] = DatabaseGuard::evaluate($driver, $database);

        $this->assertFalse($ok, "Expected refusal for {$driver}:'{$database}' but got: {$reason}");
        $this->assertNotSame('', $reason);
    }

    public function test_explicit_allowlist_permits_a_provider_prefixed_production_name(): void
    {
        [$ok] = DatabaseGuard::evaluate('mysql', 'u123_zjewel', ['u123_zjewel']);
        $this->assertTrue($ok);

        [$okOther] = DatabaseGuard::evaluate('mysql', 'u123_other', ['u123_zjewel']);
        $this->assertFalse($okOther, 'allow-list entries are exact names, not prefixes');
    }

    public function test_deny_list_beats_the_allowlist(): void
    {
        foreach (['byapari', 'zaylotix', 'mysql', 'information_schema'] as $name) {
            [$ok, $reason] = DatabaseGuard::evaluate('mysql', $name, [$name, strtoupper($name)]);
            $this->assertFalse($ok, "allow-listing '{$name}' must not override the deny-list ({$reason})");
        }
    }

    public function test_every_denied_name_is_lower_case_and_the_pattern_never_matches_one(): void
    {
        foreach (DatabaseGuard::DENIED as $name) {
            $this->assertSame(strtolower($name), $name, 'DENIED entries must be lower-case because evaluate() lower-cases input');
            $this->assertSame(0, preg_match(DatabaseGuard::ALLOW_PATTERN, $name), "approved pattern must not match denied name '{$name}'");
        }
    }
}
