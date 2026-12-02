<?php

namespace Tests\Unit\Gold\Pricing;

use App\Support\Gold\Pricing\GoldPriceCalculator;
use App\Support\Gold\Pricing\PriceBreakdown;
use App\Support\Gold\Pricing\PriceRequest;
use App\Support\Gold\Purity;
use App\Support\Gold\Weight;
use App\Support\Math\Decimal;
use InvalidArgumentException;

/**
 * Shorthand for building requests, so each test names only what it is about.
 *
 * Options (all optional):
 *   gross       grams as a string, or a Weight         default '11.664' (exactly 1 bhori)
 *   stone       grams as a string, or a Weight         default '0'
 *   purity      Purity                                 default 22K
 *   rate        taka per bhori                         default '118000'
 *   wastage, making, discount, tax, rounding           the value objects; default none / no tax / 2dp half-up
 *   stoneCharge taka                                   default '0'
 *
 * Expected amounts in the tests are written at money scale ("136530.00") and compared as
 * exact decimals; an unexpected extra decimal ("136530.001") therefore still fails.
 */
trait BuildsPriceRequests
{
    private const OPTIONS = ['gross', 'stone', 'purity', 'rate', 'wastage', 'making', 'stoneCharge', 'discount', 'tax', 'rounding'];

    protected function request(array $options = []): PriceRequest
    {
        $unknown = array_diff_key($options, array_flip(self::OPTIONS));
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown fixture option(s): '.implode(', ', array_keys($unknown)));
        }

        $options += ['gross' => '11.664', 'stone' => '0', 'purity' => null, 'rate' => '118000', 'wastage' => null,
            'making' => null, 'stoneCharge' => '0', 'discount' => null, 'tax' => null, 'rounding' => null];

        return new PriceRequest(
            grossWeight: $this->weight($options['gross']),
            purity: $options['purity'] ?? Purity::karat(22),
            ratePerBhori: $options['rate'],
            stoneWeight: $this->weight($options['stone']),
            wastage: $options['wastage'],
            makingCharge: $options['making'],
            stoneCharge: $options['stoneCharge'],
            discount: $options['discount'],
            taxPolicy: $options['tax'],
            roundingPolicy: $options['rounding'],
        );
    }

    protected function quote(array $options = []): PriceBreakdown
    {
        return GoldPriceCalculator::quote($this->request($options));
    }

    private function weight(string|Weight $grams): Weight
    {
        return $grams instanceof Weight ? $grams : Weight::fromGrams($grams);
    }

    /**
     * @param  array<string, string>  $expected  amount name => expected value, written at money scale
     */
    protected function assertAmounts(array $expected, PriceBreakdown $q, string $context = ''): void
    {
        $actual = [
            'gold_value' => $q->goldValue,
            'wastage_value' => $q->wastageValue,
            'making_charge' => $q->makingCharge,
            'stone_charge' => $q->stoneCharge,
            'subtotal' => $q->subtotal,
            'discount' => $q->discount,
            'taxable_base' => $q->taxableBase,
            'tax' => $q->tax,
            'total_before_rounding' => $q->totalBeforeRounding,
            'round_off' => $q->roundOff,
            'grand_total' => $q->grandTotal,
        ];

        foreach ($expected as $name => $value) {
            $this->assertArrayHasKey($name, $actual, "unknown amount '{$name}'");
            $this->assertSame(Decimal::of($value)->toString(), $actual[$name]->toString(), trim("{$context} {$name}"));
        }
    }

    /**
     * @param  array<string, string>  $expected  gross|stone|net|wastage|billable|fine => grams
     */
    protected function assertWeights(array $expected, PriceBreakdown $q, string $context = ''): void
    {
        $actual = [
            'gross' => $q->grossWeight,
            'stone' => $q->stoneWeight,
            'net' => $q->netWeight,
            'wastage' => $q->wastageWeight,
            'billable' => $q->billableWeight,
            'fine' => $q->fineWeight,
        ];

        foreach ($expected as $name => $grams) {
            $this->assertArrayHasKey($name, $actual, "unknown weight '{$name}'");
            $this->assertSame(Decimal::of($grams)->toString(), $actual[$name]->grams()->toString(), trim("{$context} {$name} weight (g)"));
        }
    }
}
