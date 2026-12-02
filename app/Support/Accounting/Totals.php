<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;

/**
 * @internal Exact sums over lists of lines (shared by JournalDraft and PostedJournal).
 */
final class Totals
{
    /** @param list<MoneyLine> $lines */
    public static function debits(array $lines): Decimal
    {
        return self::money($lines, Side::Debit);
    }

    /** @param list<MoneyLine> $lines */
    public static function credits(array $lines): Decimal
    {
        return self::money($lines, Side::Credit);
    }

    /** @param list<GoldLine> $lines */
    public static function fineIn(array $lines): Decimal
    {
        return self::fine($lines, Direction::In);
    }

    /** @param list<GoldLine> $lines */
    public static function fineOut(array $lines): Decimal
    {
        return self::fine($lines, Direction::Out);
    }

    /** @param list<MoneyLine> $lines */
    private static function money(array $lines, Side $side): Decimal
    {
        $total = Decimal::zero();
        foreach ($lines as $line) {
            if ($line->side === $side) {
                $total = $total->add($line->amount);
            }
        }

        return $total;
    }

    /** @param list<GoldLine> $lines */
    private static function fine(array $lines, Direction $direction): Decimal
    {
        $total = Decimal::zero();
        foreach ($lines as $line) {
            if ($line->direction === $direction) {
                $total = $total->add($line->fineGrams);
            }
        }

        return $total;
    }
}
