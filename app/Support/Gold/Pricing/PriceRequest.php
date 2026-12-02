<?php

declare(strict_types=1);

namespace App\Support\Gold\Pricing;

use App\Support\Gold\Purity;
use App\Support\Gold\Weight;
use App\Support\Math\Decimal;
use InvalidArgumentException;

/**
 * Everything the calculator needs to price one piece. Validated on construction, so an
 * invalid request (stone heavier than the piece, a non-positive rate ...) cannot exist.
 *
 * Optional parts default to "nothing": no stone, no wastage, no making charge, no stone
 * charge, no discount, NO TAX (not a legal default — zero), 2-decimal HALF_UP rounding.
 *
 * Money and rates are Decimals (or strings/ints, converted with Decimal::of); floats are rejected.
 */
final readonly class PriceRequest
{
    public Weight $grossWeight;

    public Weight $stoneWeight;

    /** gross − stone */
    public Weight $netWeight;

    public Purity $purity;

    /** Taka per bhori for THIS purity (every purity has its own rate). */
    public Decimal $ratePerBhori;

    public Wastage $wastage;

    public MakingCharge $makingCharge;

    /** Stones are priced separately: a flat amount in taka. */
    public Decimal $stoneCharge;

    public Discount $discount;

    public TaxPolicy $taxPolicy;

    public RoundingPolicy $roundingPolicy;

    /**
     * @param  mixed  $ratePerBhori  taka per bhori, greater than zero
     * @param  mixed  $stoneCharge  taka, zero or more
     *
     * @throws InvalidArgumentException negative weights, stone heavier than gross, rate <= 0, negative stone charge
     */
    public function __construct(
        Weight $grossWeight,
        Purity $purity,
        mixed $ratePerBhori,
        ?Weight $stoneWeight = null,
        ?Wastage $wastage = null,
        ?MakingCharge $makingCharge = null,
        mixed $stoneCharge = 0,
        ?Discount $discount = null,
        ?TaxPolicy $taxPolicy = null,
        ?RoundingPolicy $roundingPolicy = null,
    ) {
        $stoneWeight ??= Weight::zero();

        if ($grossWeight->isNegative()) {
            throw new InvalidArgumentException("Gross weight cannot be negative, got {$grossWeight}.");
        }
        if ($stoneWeight->isNegative()) {
            throw new InvalidArgumentException("Stone weight cannot be negative, got {$stoneWeight}.");
        }
        if ($stoneWeight->gt($grossWeight)) {
            throw new InvalidArgumentException("Stone weight ({$stoneWeight}) cannot exceed gross weight ({$grossWeight}).");
        }

        $this->grossWeight = $grossWeight;
        $this->stoneWeight = $stoneWeight;
        $this->netWeight = $grossWeight->sub($stoneWeight);
        $this->purity = $purity;
        $this->ratePerBhori = Guard::positive($ratePerBhori, 'Rate per bhori');
        $this->wastage = $wastage ?? Wastage::none();
        $this->makingCharge = $makingCharge ?? MakingCharge::none();
        $this->stoneCharge = Guard::nonNegative($stoneCharge, 'Stone charge');
        $this->discount = $discount ?? Discount::none();
        $this->taxPolicy = $taxPolicy ?? TaxPolicy::none();
        $this->roundingPolicy = $roundingPolicy ?? RoundingPolicy::default();
    }
}
