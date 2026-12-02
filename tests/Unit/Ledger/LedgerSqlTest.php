<?php

namespace Tests\Unit\Ledger;

use App\Support\Ledger\LedgerSql;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/** Exact reading/summing of DECIMAL columns on SQLite (REAL affinity + PDO floats must never reach a balance). */
class LedgerSqlTest extends TestCase
{
    public function test_sums_of_values_that_drift_as_floats_are_exact(): void
    {
        DB::statement('CREATE TEMP TABLE t (v NUMERIC)');
        foreach (array_fill(0, 1000, '0.10') as $v) {
            DB::table('t')->insert(['v' => $v]);
        }
        DB::table('t')->insert(['v' => '0.00001']);

        $raw = DB::selectOne('SELECT SUM(v) AS s FROM t')->s;
        $this->assertIsFloat($raw, 'the naive SQLite path returns a float');

        $exact = DB::selectOne('SELECT '.LedgerSql::sum('v', 5).' AS s FROM t')->s;
        $this->assertSame('100.00001', LedgerSql::decimal($exact, 5)->toString());
        $this->assertSame('0.00001', LedgerSql::decimal(DB::selectOne('SELECT '.LedgerSql::value("'0.00001'", 5).' AS s')->s, 5)->toString());
    }

    public function test_a_float_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LedgerSql::decimal(1.5, 2);
    }
}
