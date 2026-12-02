<?php

namespace App\Support\Reports;

use App\Support\Ledger\LedgerSql;

/**
 * @internal Exact reading for the reports: every DECIMAL column or SUM goes through LedgerSql (integers of minor units on
 * SQLite, exact DECIMAL strings on MySQL) and comes back as a fixed-scale string. Nothing is a float, nothing is rounded.
 */
final class Exact
{
    public const M = LedgerSql::MONEY_SCALE;   // 2

    public const G = LedgerSql::GRAMS_SCALE;   // 5

    public static function sum(string $expr, int $scale, string $alias): string
    {
        return LedgerSql::sum($expr, $scale).' as '.$alias;
    }

    public static function val(string $expr, int $scale, string $alias): string
    {
        return LedgerSql::value($expr, $scale).' as '.$alias;
    }

    public static function str(mixed $raw, int $scale): string
    {
        return LedgerSql::decimal($raw, $scale)->toScale($scale);
    }
}
