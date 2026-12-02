<?php

declare(strict_types=1);

namespace App\Support\Gold\Pricing;

use App\Support\Math\Decimal;

/**
 * Making charge (মজুরি).
 *
 * BASE OF THE WEIGHT-BASED TYPES: per_gram and per_bhori are charged on the NET
 * weight (gross − stone) and NOT on net + wastage. Wastage is gold; making is
 * labour on the piece, and the piece weighs its net weight.
 *
 *   none               — nothing
 *   per_gram a         — net grams × a
 *   per_bhori a        — net weight in bhori × a (the exact fraction of a bhori: 0.5 bhori = half of a)
 *   fixed f            — a flat f taka
 *   percent_of_gold p  — p % of the gold value of the NET weight, taken from the gold-value
 *                        line as it is printed (already rounded), so the invoice can be re-checked by hand
 */
final readonly class MakingCharge
{
    private function __construct(
        public MakingChargeType $type,
        /** taka per gram / taka per bhori / taka / percent; zero for None */
        public Decimal $value,
    ) {
    }

    public static function none(): self
    {
        return new self(MakingChargeType::None, Decimal::zero());
    }

    public static function perGram(mixed $takaPerGram): self
    {
        return new self(MakingChargeType::PerGram, Guard::nonNegative($takaPerGram, 'Making charge per gram'));
    }

    public static function perBhori(mixed $takaPerBhori): self
    {
        return new self(MakingChargeType::PerBhori, Guard::nonNegative($takaPerBhori, 'Making charge per bhori'));
    }

    public static function fixed(mixed $taka): self
    {
        return new self(MakingChargeType::Fixed, Guard::nonNegative($taka, 'Fixed making charge'));
    }

    public static function percentOfGold(mixed $percent): self
    {
        return new self(MakingChargeType::PercentOfGold, Guard::nonNegative($percent, 'Making charge percent'));
    }
}
