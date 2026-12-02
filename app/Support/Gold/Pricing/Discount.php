<?php

declare(strict_types=1);

namespace App\Support\Gold\Pricing;

use App\Support\Math\Decimal;

/**
 * A discount on the subtotal (gold + wastage + making + stone).
 *
 *   none        — nothing
 *   fixed f     — f taka (rejected at quote time if it exceeds the subtotal)
 *   percent p   — p % of the subtotal, 0 to 100
 */
final readonly class Discount
{
    private function __construct(
        public DiscountType $type,
        /** taka for Fixed, percent for Percent, zero for None */
        public Decimal $value,
    ) {
    }

    public static function none(): self
    {
        return new self(DiscountType::None, Decimal::zero());
    }

    public static function fixed(mixed $taka): self
    {
        return new self(DiscountType::Fixed, Guard::nonNegative($taka, 'Fixed discount'));
    }

    public static function percent(mixed $percent): self
    {
        return new self(DiscountType::Percent, Guard::percentUpToHundred($percent, 'Discount percent'));
    }
}
