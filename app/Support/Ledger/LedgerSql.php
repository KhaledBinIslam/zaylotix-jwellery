<?php

namespace App\Support\Ledger;

use App\Support\Math\Decimal;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * @internal Exact reading and summing of the ledger's DECIMAL columns on every supported driver.
 *
 * MySQL/MariaDB: DECIMAL(16,2)/(16,5) are exact, SUM() over them is exact and PDO returns the value as a decimal
 * STRING, so columns and sums are read as they are.
 *
 * SQLite (the test-suite driver): a DECIMAL column has NUMERIC affinity, so "1250.50" is stored as the REAL
 * 1250.5, PHP's PDO returns REAL columns as PHP floats, and SUM() over REALs accumulates binary rounding error.
 * None of that may reach a balance. Every value is therefore read as an INTEGER count of minor units
 * (paisa = 10^-2, grams at 10^-5): ROUND(x * 10^scale) of one stored value is exact because each stored value
 * has at most `scale` decimals and fewer than 15 significant digits, and SUM() of INTEGERs is exact. The minor
 * units are turned back into a Decimal with bcmath. Limit (documented): exact for |value| < 9 * 10^13 BDT /
 * 9 * 10^10 g per stored value, far beyond any shop; MySQL has no such limit.
 */
final class LedgerSql
{
    public const MONEY_SCALE = 2;

    public const GRAMS_SCALE = 5;

    public static function isSqlite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }

    /** SELECT expression reading one decimal column (or expression) exactly. */
    public static function value(string $expression, int $scale): string
    {
        return self::isSqlite()
            ? 'CAST(ROUND(('.$expression.') * '.self::factor($scale).') AS INTEGER)'
            : $expression;
    }

    /** SELECT expression summing a decimal column (or expression) exactly. */
    public static function sum(string $expression, int $scale): string
    {
        return self::isSqlite()
            ? 'COALESCE(SUM(CAST(ROUND(('.$expression.') * '.self::factor($scale).') AS INTEGER)), 0)'
            : 'COALESCE(SUM('.$expression.'), 0)';
    }

    /** Turn what value()/sum() returned into an exact Decimal. */
    public static function decimal(mixed $raw, int $scale): Decimal
    {
        if ($raw === null) {
            return Decimal::zero();
        }
        if (is_float($raw)) {
            throw new InvalidArgumentException('A ledger value was read as a float; read it through LedgerSql::value()/sum().');
        }

        if (self::isSqlite()) {
            return Decimal::of(is_int($raw) ? $raw : (string) $raw)->div(self::factor($scale), $scale);
        }

        return Decimal::of(is_int($raw) ? $raw : (string) $raw);
    }

    private static function factor(int $scale): string
    {
        return '1'.str_repeat('0', $scale);
    }
}
