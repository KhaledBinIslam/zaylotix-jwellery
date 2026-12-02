<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;
use DateTimeImmutable;

/**
 * One line of a party's gold statement. Exactly one of the in / out pairs is non-zero.
 * Running balances are on the account's normal side and in grams.
 */
final readonly class GoldStatementRow
{
    public function __construct(
        public DateTimeImmutable $date,
        public int|string|null $journalId,
        public ?string $sourceType,
        public int|string|null $sourceId,
        public string $memo,
        public string $purity,
        public Decimal $weightIn,
        public Decimal $weightOut,
        public Decimal $fineIn,
        public Decimal $fineOut,
        /** Running net weight after this row (adds different purities as plain grams). */
        public Decimal $balanceWeight,
        /** Running net fine (24K-equivalent) weight after this row. */
        public Decimal $balanceFine,
    ) {
    }
}
