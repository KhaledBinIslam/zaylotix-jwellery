<?php

declare(strict_types=1);

namespace App\Support\Gold\Pricing;

use App\Support\Math\Decimal;
use App\Support\Math\RoundingMode;
use InvalidArgumentException;

/**
 * How money is rounded. Two independent levels:
 *
 *  1. COMPONENT rounding — every money component (gold value, wastage value, making,
 *     stone, discount, taxable base, tax) is rounded on its own, once, to $moneyScale
 *     decimals with $moneyMode. Subtotal and total are sums of those already-rounded
 *     components, so a printed invoice always adds up.
 *
 *  2. FINAL rounding (optional) — the total can be rounded to a multiple of $step
 *     (nearest 1, 5, 10 taka ...) with its own $stepMode. The difference is reported
 *     as the invoice's round-off (negative when rounded down).
 *
 * Defaults: 2 decimals, HALF_UP, no final step.
 */
final readonly class RoundingPolicy
{
    /** Sanity ceiling for the money scale (persisted money is DECIMAL(16,2)). */
    public const MAX_MONEY_SCALE = 8;

    public int $moneyScale;

    public RoundingMode $moneyMode;

    /** null = no final rounding */
    public ?Decimal $step;

    public RoundingMode $stepMode;

    /** @param  mixed  $step  null for none, else a positive amount with at most $moneyScale decimals (e.g. 1, 5, 10, "0.5") */
    public function __construct(
        int $moneyScale = 2,
        RoundingMode $moneyMode = RoundingMode::HalfUp,
        mixed $step = null,
        RoundingMode $stepMode = RoundingMode::HalfUp,
    ) {
        if ($moneyScale < 0 || $moneyScale > self::MAX_MONEY_SCALE) {
            throw new InvalidArgumentException('Money scale must be between 0 and '.self::MAX_MONEY_SCALE.", got {$moneyScale}.");
        }

        $stepValue = $step === null ? null : Guard::positive($step, 'Rounding step');
        if ($stepValue !== null && $stepValue->scale() > $moneyScale) {
            // a finer step would make the grand total (and the round-off) finer than every component
            throw new InvalidArgumentException("Rounding step {$stepValue} has more decimals than the money scale ({$moneyScale}).");
        }

        $this->moneyScale = $moneyScale;
        $this->moneyMode = $moneyMode;
        $this->step = $stepValue;
        $this->stepMode = $stepMode;
    }

    public static function default(): self
    {
        return new self;
    }
}
