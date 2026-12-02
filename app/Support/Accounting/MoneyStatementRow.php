<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;
use DateTimeImmutable;

/** One line of a party's money statement: debit / credit columns and the running balance after it. */
final readonly class MoneyStatementRow
{
    public function __construct(
        public DateTimeImmutable $date,
        public int|string|null $journalId,
        public ?string $sourceType,
        public int|string|null $sourceId,
        public string $memo,
        public Decimal $debit,
        public Decimal $credit,
        /** Running balance after this row, on the account's normal side. */
        public Decimal $balance,
    ) {
    }
}
