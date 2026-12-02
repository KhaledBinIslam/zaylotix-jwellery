<?php

declare(strict_types=1);

namespace App\Support\Gold\Pricing;

use App\Support\Math\Decimal;

/**
 * A tax added ON TOP of the price (exclusive). Rate and base are per-shop settings:
 * nothing here — and nothing in the calculator — assumes a legal default.
 *
 * "No tax" is just a rate of zero; TaxPolicy::none() is shorthand for that.
 */
final readonly class TaxPolicy
{
    private function __construct(
        /** percent, e.g. "7.5"; zero means no tax */
        public Decimal $ratePercent,
        public TaxBase $base,
    ) {
    }

    public static function none(): self
    {
        return new self(Decimal::zero(), TaxBase::All);
    }

    /** @param  mixed  $ratePercent  string|int|Decimal, zero or more (floats rejected) */
    public static function exclusive(mixed $ratePercent, TaxBase $base = TaxBase::All): self
    {
        return new self(Guard::nonNegative($ratePercent, 'Tax rate'), $base);
    }

    public function isZeroRated(): bool
    {
        return $this->ratePercent->isZero();
    }
}
