<?php

namespace Tests\Unit\Gold\Pricing;

use App\Support\Gold\Pricing\Discount;
use App\Support\Gold\Pricing\GoldPriceCalculator;
use App\Support\Gold\Pricing\MakingCharge;
use App\Support\Gold\Pricing\PriceBreakdown;
use App\Support\Gold\Pricing\RoundingPolicy;
use App\Support\Gold\Pricing\TaxBase;
use App\Support\Gold\Pricing\TaxPolicy;
use App\Support\Gold\Pricing\Wastage;
use App\Support\Gold\Weight;
use App\Support\Math\Decimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The shape of the result: lines(), toArray(), the price per gram, immutability.
 *
 * Uses the traditional-units invoice (see DiscountAndTaxTest): subtotal 156,889.90, 5% discount = 7,844.50,
 * 10% tax on everything after discount = 14,904.54, total 163,949.94.
 */
class PriceBreakdownTest extends TestCase
{
    use BuildsPriceRequests;

    private function invoice(array $options = []): PriceBreakdown
    {
        return $this->quote($options + [
            'gross' => Weight::fromBhoriAnaRattiPoint(1, 2, 3), 'rate' => '118080',
            'wastage' => Wastage::percent('8'), 'making' => MakingCharge::perBhori('6000'), 'stoneCharge' => '2500',
            'discount' => Discount::percent('5'), 'tax' => TaxPolicy::exclusive('10', TaxBase::All),
        ]);
    }

    // ------------------------------------------------------------------ lines()

    public function test_lines_are_the_invoice_top_to_bottom_with_a_negative_discount(): void
    {
        $lines = $this->invoice()->lines();

        $this->assertSame(
            ['gold_value', 'wastage_value', 'making_charge', 'stone_charge', 'subtotal', 'discount', 'tax', 'round_off', 'grand_total'],
            array_column($lines, 'key'),
        );
        $this->assertSame(
            ['136530', '10922.4', '6937.5', '2500', '156889.9', '-7844.5', '14904.54', '0', '163949.94'],
            array_map(fn (array $line) => $line['amount']->toString(), $lines),
        );
    }

    public function test_lines_amounts_are_decimals_and_each_line_has_exactly_a_key_and_an_amount(): void
    {
        foreach ($this->invoice()->lines() as $line) {
            $this->assertSame(['key', 'amount'], array_keys($line));
            $this->assertInstanceOf(Decimal::class, $line['amount']);
        }
    }

    public function test_the_lines_other_than_subtotal_and_grand_total_add_up_to_the_grand_total(): void
    {
        // 136,530.00 + 10,922.40 + 6,937.50 + 2,500.00 − 7,844.50 + 14,904.54 + 0 = 163,949.94
        $sum = Decimal::zero();
        foreach ($this->invoice()->lines() as $line) {
            if (! in_array($line['key'], ['subtotal', 'grand_total'], true)) {
                $sum = $sum->add($line['amount']);
            }
        }

        $this->assertSame('163949.94', $sum->toString());
    }

    public function test_the_lines_add_up_with_a_round_off_too(): void
    {
        // total 150,742.09 (making+wastage base), step 10 → 150,740.00, round-off −2.09
        $q = $this->invoice(['tax' => TaxPolicy::exclusive('10', TaxBase::MakingAndWastage), 'rounding' => new RoundingPolicy(step: '10')]);

        $sum = Decimal::zero();
        foreach ($q->lines() as $line) {
            if (! in_array($line['key'], ['subtotal', 'grand_total'], true)) {
                $sum = $sum->add($line['amount']);
            }
        }

        $this->assertSame('150740', $sum->toString());
        $this->assertSame('150740', $q->lines()[8]['amount']->toString());
        $this->assertSame('-2.09', $q->lines()[7]['amount']->toString());
    }

    public function test_a_missing_discount_is_a_zero_line_never_negative_zero(): void
    {
        $lines = $this->invoice(['discount' => Discount::none()])->lines();

        $this->assertSame('discount', $lines[5]['key']);
        $this->assertSame('0', $lines[5]['amount']->toString());
        $this->assertFalse($lines[5]['amount']->isNegative());
    }

    public function test_every_line_is_always_present_even_when_zero(): void
    {
        $q = $this->quote(['gross' => '11.664']);

        $this->assertCount(9, $q->lines());
        $this->assertSame('0', $q->lines()[1]['amount']->toString(), 'wastage_value');
        $this->assertSame('0', $q->lines()[6]['amount']->toString(), 'tax');
    }

    // ------------------------------------------------------------------ toArray()

    public function test_to_array_has_exactly_the_documented_keys_in_order(): void
    {
        $this->assertSame([
            'purity', 'rate_per_bhori',
            'gross_weight', 'stone_weight', 'net_weight', 'wastage_weight', 'billable_weight', 'fine_weight',
            'gold_value', 'wastage_value', 'making_charge', 'stone_charge', 'subtotal', 'discount',
            'tax_rate', 'tax_base', 'taxable_base', 'tax', 'total_before_rounding', 'round_off', 'grand_total',
            'effective_price_per_gram', 'money_scale', 'lines',
        ], array_keys($this->invoice()->toArray()));
    }

    public function test_to_array_values_for_the_invoice(): void
    {
        $a = $this->invoice()->toArray();

        $this->assertSame(['code' => '22K', 'label' => '22K', 'metal' => 'gold', 'karat' => '22', 'fineness' => '0.9166666667'], $a['purity']);
        $this->assertSame('118080', $a['rate_per_bhori']);
        // weights in grams: 13.4865; wastage 8% = 1.07892; billable 14.56542; fine = 13.4865 × 0.9166666667 = 12.36263
        $this->assertSame('13.4865', $a['gross_weight']);
        $this->assertSame('0', $a['stone_weight']);
        $this->assertSame('13.4865', $a['net_weight']);
        $this->assertSame('1.07892', $a['wastage_weight']);
        $this->assertSame('14.56542', $a['billable_weight']);
        $this->assertSame('12.36263', $a['fine_weight']);
        $this->assertSame('136530', $a['gold_value']);
        $this->assertSame('10922.4', $a['wastage_value']);
        $this->assertSame('6937.5', $a['making_charge']);
        $this->assertSame('2500', $a['stone_charge']);
        $this->assertSame('156889.9', $a['subtotal']);
        $this->assertSame('7844.5', $a['discount'], 'the positive amount taken off, unlike the signed line');
        $this->assertSame('10', $a['tax_rate']);
        $this->assertSame('all', $a['tax_base']);
        $this->assertSame('149045.4', $a['taxable_base']);
        $this->assertSame('14904.54', $a['tax']);
        $this->assertSame('163949.94', $a['total_before_rounding']);
        $this->assertSame('0', $a['round_off']);
        $this->assertSame('163949.94', $a['grand_total']);
        $this->assertSame(2, $a['money_scale']);
        $this->assertSame('-7844.5', $a['lines'][5]['amount']);
    }

    public function test_to_array_is_json_safe_with_no_floats_anywhere(): void
    {
        foreach ([$this->invoice(), $this->quote(['gross' => '0']), $this->quote(['gross' => '3', 'rate' => '7.776'])] as $q) {
            $array = $q->toArray();

            array_walk_recursive($array, function ($value, $key) {
                $this->assertTrue(is_string($value) || is_int($value) || $value === null, "'{$key}' is ".get_debug_type($value));
            });
            $this->assertSame($array, json_decode(json_encode($array, JSON_THROW_ON_ERROR), true), 'a JSON round trip changes nothing');
        }
    }

    public function test_to_array_reports_a_missing_price_per_gram_as_null(): void
    {
        $this->assertNull($this->quote(['gross' => '0'])->toArray()['effective_price_per_gram']);
    }

    public function test_to_array_agrees_with_the_properties(): void
    {
        $q = $this->invoice();
        $a = $q->toArray();

        foreach ([
            'gold_value' => $q->goldValue, 'wastage_value' => $q->wastageValue, 'making_charge' => $q->makingCharge,
            'stone_charge' => $q->stoneCharge, 'subtotal' => $q->subtotal, 'discount' => $q->discount,
            'taxable_base' => $q->taxableBase, 'tax' => $q->tax, 'total_before_rounding' => $q->totalBeforeRounding,
            'round_off' => $q->roundOff, 'grand_total' => $q->grandTotal, 'rate_per_bhori' => $q->ratePerBhori,
            'tax_rate' => $q->taxRatePercent, 'effective_price_per_gram' => $q->effectivePricePerGram,
        ] as $key => $decimal) {
            $this->assertSame($decimal->toString(), $a[$key], $key);
        }
        foreach ([
            'gross_weight' => $q->grossWeight, 'stone_weight' => $q->stoneWeight, 'net_weight' => $q->netWeight,
            'wastage_weight' => $q->wastageWeight, 'billable_weight' => $q->billableWeight, 'fine_weight' => $q->fineWeight,
        ] as $key => $weight) {
            $this->assertSame($weight->grams()->toString(), $a[$key], $key);
        }
        $this->assertSame(array_map(fn ($l) => ['key' => $l['key'], 'amount' => $l['amount']->toString()], $q->lines()), $a['lines']);
    }

    public function test_the_money_scale_is_reported_so_a_template_can_print_fixed_decimals(): void
    {
        $two = $this->quote(['gross' => '11.664', 'making' => MakingCharge::fixed('0.5')]);
        $zero = $this->quote(['gross' => '11.664', 'rounding' => new RoundingPolicy(moneyScale: 0)]);

        $this->assertSame('118000.50', $two->grandTotal->toScale($two->moneyScale));
        $this->assertSame('118000', $zero->grandTotal->toScale($zero->moneyScale));
        $this->assertSame(0, $zero->toArray()['money_scale']);
    }

    // ------------------------------------------------------------------ price per gram

    public static function pricesPerGram(): array
    {
        return [
            // 118,000 / 11.664 = 10,116.598079… → 4 decimals: 10,116.5981 (the 5th decimal is 7 → up)
            '1 bhori at 118,000' => [['gross' => '11.664', 'rate' => '118000'], '10116.5981'],
            // gold 3 g × 7.776 / 11.664 = 2.00; 2 / 3 = 0.666666… → 0.6667
            'two thirds' => [['gross' => '3', 'rate' => '7.776'], '0.6667'],
            // gold 3 g × 3.888 / 11.664 = 1.00; 1 / 3 = 0.333333… → 0.3333
            'one third' => [['gross' => '3', 'rate' => '3.888'], '0.3333'],
            // an exact quotient keeps no padding zeros: 30,000 / 3 g
            'exact' => [['gross' => '3', 'rate' => '116640'], '10000'],
            // it is the GRAND total that is divided: 1,234.56 rounds to 1,230.00 and 1,230 / 3 g = 410 exactly
            // (before rounding it would have been 1,234.56 / 3 = 411.52)
            'after the round-off' => [['gross' => '3', 'rate' => '7.776', 'making' => MakingCharge::fixed('1232.56'), 'rounding' => new RoundingPolicy(step: '10')], '410'],
        ];
    }

    #[DataProvider('pricesPerGram')]
    public function test_the_effective_price_per_gram_is_the_grand_total_over_the_net_grams_at_scale_4(array $options, string $expected): void
    {
        $this->assertSame($expected, $this->quote($options)->effectivePricePerGram->toString());
    }

    public function test_the_effective_price_per_gram_of_the_invoice(): void
    {
        // 163,949.94 / 13.4865 g: 13.4865 × 12,156 = 163,941.894, remainder 8.046 → 8.046 / 13.4865 = 0.5966 → 12,156.5966
        $this->assertSame('12156.5966', $this->invoice()->effectivePricePerGram->toString());
    }

    public function test_the_price_per_gram_is_over_the_net_weight_not_the_billable_weight(): void
    {
        // 10 g net at 116,640 = 100,000.00; wastage 10% = 1 g = 10,000.00 more → total 110,000.00; / 10 g = 11,000
        // (over the billable 11 g it would be 10,000)
        $q = $this->quote(['gross' => '10', 'rate' => '116640', 'wastage' => Wastage::percent('10')]);

        $this->assertAmounts(['grand_total' => '110000.00'], $q);
        $this->assertSame('11000', $q->effectivePricePerGram->toString());
    }

    public function test_no_price_per_gram_when_there_is_no_net_weight(): void
    {
        $this->assertNull($this->quote(['gross' => '0'])->effectivePricePerGram);
        $this->assertNull($this->quote(['gross' => '2', 'stone' => '2', 'stoneCharge' => '900'])->effectivePricePerGram);
    }

    // ------------------------------------------------------------------ immutability and determinism

    public function test_the_breakdown_cannot_be_modified(): void
    {
        $q = $this->invoice();

        foreach ([
            'grandTotal' => fn () => $q->grandTotal = Decimal::zero(),
            'netWeight' => fn () => $q->netWeight = Weight::zero(),
            'taxBase' => fn () => $q->taxBase = TaxBase::MakingOnly,
        ] as $property => $mutate) {
            try {
                $mutate();
                $this->fail("{$property} was modified");
            } catch (\Error $e) {
                $this->assertStringContainsString('readonly', $e->getMessage());
            }
        }
        $this->assertSame('163949.94', $q->grandTotal->toString());
    }

    public function test_the_request_and_its_value_objects_cannot_be_modified(): void
    {
        $request = $this->request(['wastage' => Wastage::percent('8'), 'tax' => TaxPolicy::exclusive('5')]);

        foreach ([
            'request' => fn () => $request->ratePerBhori = Decimal::of(1),
            'wastage' => fn () => $request->wastage->value = Decimal::of(99),
            'tax policy' => fn () => $request->taxPolicy->ratePercent = Decimal::of(99),
            'rounding policy' => fn () => $request->roundingPolicy->moneyScale = 5,
            'discount' => fn () => $request->discount->value = Decimal::of(5),
            'making charge' => fn () => $request->makingCharge->value = Decimal::of(5),
        ] as $what => $mutate) {
            try {
                $mutate();
                $this->fail("{$what} was modified");
            } catch (\Error) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_quoting_is_a_pure_function_the_same_request_always_gives_the_same_answer(): void
    {
        $request = $this->request([
            'gross' => '23.5', 'rate' => '118000', 'wastage' => Wastage::percent('6'),
            'making' => MakingCharge::perGram('450'), 'discount' => Discount::fixed('2000'),
            'tax' => TaxPolicy::exclusive('5', TaxBase::MakingAndWastage),
        ]);

        $first = GoldPriceCalculator::quote($request)->toArray();
        // quote something else in between, then the same request again
        $this->quote(['gross' => '1']);
        $second = GoldPriceCalculator::quote($request)->toArray();

        $this->assertSame($first, $second);
    }
}
