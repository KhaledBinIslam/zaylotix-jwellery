<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;

/** One account line of a financial statement; amount is on the account's normal side (negative = abnormal). */
final readonly class StatementLine
{
    public function __construct(
        public AccountRef $account,
        public Decimal $amount,
    ) {
    }
}
