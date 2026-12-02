<?php

namespace App\Support\Mortgage;

use App\Support\Math\Decimal;
use DateTimeImmutable;

/**
 * A payment larger than everything owed on its date (principal outstanding + interest due).
 * The engine never "keeps" the excess as credit: the caller must reject or reduce the payment.
 */
final class OverpaymentException extends MortgageException
{
    public function __construct(
        public readonly Decimal $attempted,
        public readonly Decimal $maximumPayable,
        public readonly DateTimeImmutable $date,
    ) {
        parent::__construct(sprintf(
            'Payment of %s on %s exceeds the total payable of %s (principal outstanding + interest due).',
            $attempted->toString(),
            Dates::format($date),
            $maximumPayable->toString(),
        ));
    }
}
