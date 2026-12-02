<?php

declare(strict_types=1);

namespace App\Support\Gold\Pricing;

use App\Support\Gold\Purity;
use App\Support\Gold\Weight;
use App\Support\Math\Decimal;

/**
 * The result of GoldPriceCalculator::quote(): every number behind a price, immutable.
 *
 * ADDING UP. Every money amount below is already rounded to $moneyScale, and
 *
 *      subtotal            = goldValue + wastageValue + makingCharge + stoneCharge
 *      totalBeforeRounding = subtotal − discount + tax
 *      grandTotal          = totalBeforeRounding + roundOff
 *
 * hold EXACTLY (they are sums of the printed lines, not recomputed from weights).
 *
 * WEIGHTS are exact: wastageWeight and billableWeight are not rounded (a percentage of a
 * 5-decimal weight can need more decimals); use Weight::toDatabase() when persisting.
 * fineWeight is the one weight that is rounded (to 5 decimals, by Purity::fineWeight()).
 *
 * toArray() amounts are normalised Decimal strings ("1250.5", "0"): use $moneyScale with
 * Decimal::toScale() for fixed-decimals display ("1250.50").
 */
final readonly class PriceBreakdown
{
    public function __construct(
        public Purity $purity,
        public Decimal $ratePerBhori,
        // weights
        public Weight $grossWeight,
        public Weight $stoneWeight,
        /** gross − stone */
        public Weight $netWeight,
        /** the extra gold billed on top of the net weight */
        public Weight $wastageWeight,
        /** net + wastage */
        public Weight $billableWeight,
        /** net × purity fineness (5 decimals, HALF_UP) */
        public Weight $fineWeight,
        // money
        public Decimal $goldValue,
        public Decimal $wastageValue,
        public Decimal $makingCharge,
        public Decimal $stoneCharge,
        public Decimal $subtotal,
        /** the amount taken off (zero or positive) */
        public Decimal $discount,
        public Decimal $taxRatePercent,
        public TaxBase $taxBase,
        /** the amount the tax rate is applied to, after the discount has been spread over it */
        public Decimal $taxableBase,
        public Decimal $tax,
        public Decimal $totalBeforeRounding,
        /** grandTotal − totalBeforeRounding: negative when the final rounding went down */
        public Decimal $roundOff,
        public Decimal $grandTotal,
        /** grandTotal / net grams at scale 4 (HALF_UP); null when the net weight is zero */
        public ?Decimal $effectivePricePerGram,
        public int $moneyScale,
    ) {
    }

    /**
     * The invoice, top to bottom. Always the same nine keys in the same order, so a template
     * can hide the zero rows it does not want:
     *
     *   gold_value, wastage_value, making_charge, stone_charge,   — the charges (positive)
     *   subtotal,                                                 — their sum (a marker, not an extra charge)
     *   discount,                                                 — SIGNED: zero or NEGATIVE
     *   tax,                                                      — positive
     *   round_off,                                                — signed
     *   grand_total                                               — the amount due (a marker)
     *
     * The amounts of all lines EXCEPT 'subtotal' and 'grand_total' add up to the grand total.
     *
     * @return list<array{key: string, amount: Decimal}>
     */
    public function lines(): array
    {
        return [
            ['key' => 'gold_value', 'amount' => $this->goldValue],
            ['key' => 'wastage_value', 'amount' => $this->wastageValue],
            ['key' => 'making_charge', 'amount' => $this->makingCharge],
            ['key' => 'stone_charge', 'amount' => $this->stoneCharge],
            ['key' => 'subtotal', 'amount' => $this->subtotal],
            ['key' => 'discount', 'amount' => $this->discount->neg()],
            ['key' => 'tax', 'amount' => $this->tax],
            ['key' => 'round_off', 'amount' => $this->roundOff],
            ['key' => 'grand_total', 'amount' => $this->grandTotal],
        ];
    }

    /**
     * JSON-safe: strings, ints, null and arrays only — no floats. Weights are in grams.
     * 'discount' is the positive amount taken off (unlike the signed 'discount' line in 'lines').
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $lines = [];
        foreach ($this->lines() as $line) {
            $lines[] = ['key' => $line['key'], 'amount' => $line['amount']->toString()];
        }

        return [
            'purity' => $this->purity->toArray(),
            'rate_per_bhori' => $this->ratePerBhori->toString(),
            'gross_weight' => $this->grossWeight->grams()->toString(),
            'stone_weight' => $this->stoneWeight->grams()->toString(),
            'net_weight' => $this->netWeight->grams()->toString(),
            'wastage_weight' => $this->wastageWeight->grams()->toString(),
            'billable_weight' => $this->billableWeight->grams()->toString(),
            'fine_weight' => $this->fineWeight->grams()->toString(),
            'gold_value' => $this->goldValue->toString(),
            'wastage_value' => $this->wastageValue->toString(),
            'making_charge' => $this->makingCharge->toString(),
            'stone_charge' => $this->stoneCharge->toString(),
            'subtotal' => $this->subtotal->toString(),
            'discount' => $this->discount->toString(),
            'tax_rate' => $this->taxRatePercent->toString(),
            'tax_base' => $this->taxBase->value,
            'taxable_base' => $this->taxableBase->toString(),
            'tax' => $this->tax->toString(),
            'total_before_rounding' => $this->totalBeforeRounding->toString(),
            'round_off' => $this->roundOff->toString(),
            'grand_total' => $this->grandTotal->toString(),
            'effective_price_per_gram' => $this->effectivePricePerGram?->toString(),
            'money_scale' => $this->moneyScale,
            'lines' => $lines,
        ];
    }
}
