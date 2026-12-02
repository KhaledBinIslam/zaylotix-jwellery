<?php

declare(strict_types=1);

namespace App\Support\Gold\Pricing;

use App\Support\Gold\Weight;
use App\Support\Math\Decimal;

/**
 * Wastage (ক্ষয়): extra gold the shop bills on top of the net weight.
 *
 *   none          — nothing
 *   percent p     — extra billable weight = NET weight × p / 100
 *   grams g       — extra billable weight = g (fixed; may be given as any Weight,
 *                   e.g. Wastage::grams(Weight::fromAna(1)) for "1 ana")
 *
 * "x ana per bhori" is a percentage: 1 ana per bhori = 1/16 = 6.25 %.
 * The extra weight is billed at the same rate as the gold itself and is never
 * rounded as a weight — only the resulting taka value is rounded.
 */
final readonly class Wastage
{
    private function __construct(
        public WastageType $type,
        /** percent for Percent, grams for Grams, zero for None */
        public Decimal $value,
    ) {
    }

    public static function none(): self
    {
        return new self(WastageType::None, Decimal::zero());
    }

    public static function percent(mixed $percent): self
    {
        return new self(WastageType::Percent, Guard::nonNegative($percent, 'Wastage percent'));
    }

    /** @param  mixed  $grams  a Weight, or grams as string|int|Decimal (floats rejected) */
    public static function grams(mixed $grams): self
    {
        $value = $grams instanceof Weight ? $grams->grams() : $grams;

        return new self(WastageType::Grams, Guard::nonNegative($value, 'Wastage weight'));
    }
}
