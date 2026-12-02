<?php

namespace Tests\Unit\Gold\Pricing;

use App\Support\Gold\Pricing\Discount;
use App\Support\Gold\Pricing\MakingCharge;
use App\Support\Gold\Pricing\RoundingPolicy;
use App\Support\Gold\Pricing\Wastage;
use App\Support\Gold\Purity;
use App\Support\Gold\Weight;
use App\Support\Math\RoundingMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Gold value = net grams × rate per bhori / 11.664, rounded ONCE (2 decimals, half-up).
 * Every expected number below was worked out by hand; the arithmetic is above each fixture.
 *
 * Identities used throughout:
 *   1 bhori = 11.664 g = 960 point;  1 point = 0.01215 g.   So at a rate R per bhori, one point costs R / 960:
 *     R = 118,080  → exactly 123.00 per point            R = 118,000 → 122.91666… per point
 *   and R = 116,640 → exactly 10,000 per gram (116,640 / 11.664 = 10,000).
 */
class GoldValueTest extends TestCase
{
    use BuildsPriceRequests;

    public static function goldValues(): array
    {
        return [
            // 11.664 g is exactly one bhori
            '1 bhori at 118,000' => ['11.664', '118000', '118000.00'],
            // 5.832 g is exactly half a bhori → 118,000 / 2
            'half a bhori' => ['5.832', '118000', '59000.00'],
            // 29.16 g = 2.5 bhori → 2.5 × 120,000
            '2.5 bhori at 120,000' => ['29.16', '120000', '300000.00'],
            // 116,640 / 11.664 = 10,000 per gram exactly
            '1 g at 116,640' => ['1', '116640', '10000.00'],
            // 118,000 / 11.664: 11.664 × 10,116 = 117,993.024, remainder 6.976 → 6.976 / 11.664 = 0.598 → 10,116.598…
            '1 g at 118,000' => ['1', '118000', '10116.60'],
            // 1,180,000 / 11.664: 11.664 × 101,165 = 1,179,988.56, remainder 11.44 → 11.44 / 11.664 = 0.9808 → 101,165.9808…
            '10 g at 118,000' => ['10', '118000', '101165.98'],
            // 1 point = 1/960 bhori → 118,000 / 960 = 122.91666…
            '1 point at 118,000' => ['0.01215', '118000', '122.92'],
            // 1 point at 118,080 → 118,080 / 960 = 123 exactly
            '1 point at 118,080' => ['0.01215', '118080', '123.00'],
            // 0.001 g: 118 / 11.664 = 10.1166…
            '1 milligram at 118,000' => ['0.001', '118000', '10.12'],
            // 0.00001 g (the smallest persisted weight): 1.18 / 11.664 = 0.10117…
            '0.00001 g at 118,000' => ['0.00001', '118000', '0.10'],
            // 3.333 × 117,543.5 = 391,772.4855; / 11.664: 11.664 × 33,588 = 391,770.432, remainder 2.0535 → 0.176 → 33,588.176…
            '3.333 g at a rate with decimals' => ['3.333', '117543.50', '33588.18'],
            // half a bhori of 117,543.50 = 58,771.75 exactly
            'half a bhori at a rate with decimals' => ['5.832', '117543.50', '58771.75'],
            // 123.456 × 117,543.5 = 14,511,450.336; / 11.664 = 1,244,122.971…
            '123.456 g at a rate with decimals' => ['123.456', '117543.5', '1244122.97'],
            // 59,000,000 / 11.664: 11.664 × 5,058,299 = 58,999,999.536, remainder 0.464 → 0.0398 → 5,058,299.0398
            '500 g at 118,000' => ['500', '118000', '5058299.04'],
            // 1,000,000 × 10,116.598079561… = 10,116,598,079.561 (far beyond 32-bit and float-exact range)
            'one tonne at 118,000' => ['1000000', '118000', '10116598079.56'],
        ];
    }

    #[DataProvider('goldValues')]
    public function test_gold_value_is_net_weight_times_rate_per_bhori_over_11_664(string $grams, string $rate, string $expected): void
    {
        $q = $this->quote(['gross' => $grams, 'rate' => $rate]);

        $this->assertAmounts([
            'gold_value' => $expected,
            'subtotal' => $expected,
            'grand_total' => $expected,
            'round_off' => '0',
            'tax' => '0',
            'discount' => '0',
        ], $q);
    }

    public static function traditionalWeights(): array
    {
        return [
            // 1 bhori 2 ana 3 ratti = 960 + 2×60 + 3×10 = 1,110 point = 13.4865 g; × 123 per point
            '1 bhori 2 ana 3 ratti at 118,080' => [Weight::fromBhoriAnaRattiPoint(1, 2, 3), '118080', '13.4865', '136530.00'],
            // the same weight at 118,000: 1,110 × 118,000 / 960 = 130,980,000 / 960 = 136,437.5 exactly
            '1 bhori 2 ana 3 ratti at 118,000' => [Weight::fromBhoriAnaRattiPoint(1, 2, 3), '118000', '13.4865', '136437.50'],
            // 2 bhori 3 ana 4 ratti 5 point = 1,920 + 180 + 40 + 5 = 2,145 point = 26.06175 g; × 123 = 263,835
            '2 bhori 3 ana 4 ratti 5 point at 118,080' => [Weight::fromBhoriAnaRattiPoint(2, 3, 4, 5), '118080', '26.06175', '263835.00'],
            // 1 ana = 60 point = 0.729 g → 60 × 123
            '1 ana at 118,080' => [Weight::fromAna(1), '118080', '0.729', '7380.00'],
            // 1 ratti = 10 point → 1,230
            '1 ratti at 118,080' => [Weight::fromRatti(1), '118080', '0.1215', '1230.00'],
            // 16 ana is one bhori
            '16 ana at 118,000' => [Weight::fromAna(16), '118000', '11.664', '118000.00'],
            // 1.15625 bhori = 1,110 point (1,110 / 960)
            '1.15625 bhori at 118,080' => [Weight::fromBhori('1.15625'), '118080', '13.4865', '136530.00'],
            // 0.5 point = 0.006075 g (SIX decimals): 0.5 × 123 = 61.50 — pricing keeps the weight exact
            'half a point at 118,080' => [Weight::fromBhoriAnaRattiPoint(0, 0, 0, '0.5'), '118080', '0.006075', '61.50'],
        ];
    }

    #[DataProvider('traditionalWeights')]
    public function test_traditional_unit_weights_are_priced_exactly(Weight $gross, string $rate, string $expectedGrams, string $expectedGold): void
    {
        $q = $this->quote(['gross' => $gross, 'rate' => $rate]);

        $this->assertWeights(['net' => $expectedGrams, 'billable' => $expectedGrams], $q);
        $this->assertAmounts(['gold_value' => $expectedGold, 'grand_total' => $expectedGold], $q);
    }

    public function test_a_weight_is_never_rounded_to_the_database_scale_before_pricing(): void
    {
        // 0.5 point = 0.006075 g. Rounded to 5 decimals it would be 0.00608 g and cost
        // 0.00608 / 0.01215 × 123 = 61.55; the exact weight costs 0.5 × 123 = 61.50.
        $half = Weight::fromPoint('0.5');
        $this->assertSame('0.00608', $half->toDatabase(), 'precondition: the DB scale would round it');

        $this->assertAmounts(['gold_value' => '61.50'], $this->quote(['gross' => $half, 'rate' => '118080']));
    }

    // ------------------------------------------------------------------ the rate belongs to the purity

    public function test_the_price_comes_from_the_rate_given_for_the_purity_and_purity_only_changes_the_fine_weight(): void
    {
        // same weight, same rate → same price whatever the purity; the quoted rate IS that purity's rate
        $k22 = $this->quote(['gross' => '10', 'rate' => '118000', 'purity' => Purity::karat(22)]);
        $k18 = $this->quote(['gross' => '10', 'rate' => '118000', 'purity' => Purity::karat(18)]);
        $this->assertSame('101165.98', $k22->goldValue->toScale(2));
        $this->assertSame('101165.98', $k18->goldValue->toScale(2));
        $this->assertTrue($k22->fineWeight->gt($k18->fineWeight));

        // a lower purity is priced with its own (lower) rate: 10 g of 18K at 90,000 = 900,000 / 11.664 = 77,160.49…
        // (11.664 × 77,160 = 899,994.24; remainder 5.76 → 5.76 / 11.664 = 0.4938)
        $cheaper = $this->quote(['gross' => '10', 'rate' => '90000', 'purity' => Purity::karat(18)]);
        $this->assertAmounts(['gold_value' => '77160.49'], $cheaper);
    }

    public static function purities(): array
    {
        return [
            // 10 g × 0.9166666667 = 9.166666667 → 9.16667
            '22K' => [Purity::karat(22), '9.16667'],
            // 10 × 0.875
            '21K' => [Purity::karat(21), '8.75'],
            // 10 × 0.75
            '18K' => [Purity::karat(18), '7.5'],
            // 10 × 1
            '24K' => [Purity::karat(24), '10'],
            // 10 × 0.916 (a hallmark variant with its own fineness)
            'custom 0.916' => [Purity::custom('916', '0.916'), '9.16'],
            // 10 × 0.925
            'sterling silver' => [Purity::silver('0.925'), '9.25'],
        ];
    }

    #[DataProvider('purities')]
    public function test_the_breakdown_reports_the_fine_weight_of_the_net_weight(Purity $purity, string $expectedFine): void
    {
        $q = $this->quote(['gross' => '12', 'stone' => '2', 'purity' => $purity]);

        $this->assertWeights(['net' => '10', 'fine' => $expectedFine], $q);
        $this->assertSame($purity->code, $q->purity->code);
    }

    public function test_fine_weight_is_of_the_net_weight_not_of_gross_or_wastage(): void
    {
        // net = 12 − 2 = 10 g; wastage 10% = 1 g is billed gold, not stock fineness: fine = 10 × 0.75 = 7.5
        $q = $this->quote([
            'gross' => '12', 'stone' => '2', 'purity' => Purity::karat(18),
            'wastage' => Wastage::percent('10'),
        ]);

        $this->assertWeights(['net' => '10', 'wastage' => '1', 'billable' => '11', 'fine' => '7.5'], $q);
    }

    // ------------------------------------------------------------------ zero and tiny values

    public function test_zero_net_weight_prices_to_zero_and_has_no_price_per_gram(): void
    {
        $q = $this->quote(['gross' => '0', 'rate' => '118000']);

        $this->assertAmounts(['gold_value' => '0', 'subtotal' => '0', 'grand_total' => '0'], $q);
        $this->assertWeights(['net' => '0', 'billable' => '0', 'fine' => '0'], $q);
        $this->assertNull($q->effectivePricePerGram);
    }

    public function test_a_piece_that_is_all_stone_has_zero_net_weight(): void
    {
        // 1.215 g gross, 1.215 g stone → nothing to price as gold
        $q = $this->quote(['gross' => '1.215', 'stone' => '1.215']);

        $this->assertWeights(['net' => '0'], $q);
        $this->assertAmounts(['gold_value' => '0', 'grand_total' => '0'], $q);
        $this->assertNull($q->effectivePricePerGram);
    }

    public static function everyMakingChargeOnAZeroNetWeight(): array
    {
        return [
            'none' => [MakingCharge::none(), '0'],
            // 0 g × 450
            'per gram' => [MakingCharge::perGram('450'), '0'],
            // 0 bhori × 6,000
            'per bhori' => [MakingCharge::perBhori('6000'), '0'],
            // 12% of a gold value of 0.00
            'percent of gold' => [MakingCharge::percentOfGold('12'), '0'],
            // a flat charge does not depend on weight: a repair or polishing job
            'fixed' => [MakingCharge::fixed('500'), '500'],
        ];
    }

    #[DataProvider('everyMakingChargeOnAZeroNetWeight')]
    public function test_weight_based_making_charges_vanish_on_a_zero_net_weight_but_a_flat_one_does_not(MakingCharge $making, string $expected): void
    {
        $q = $this->quote(['gross' => '1.215', 'stone' => '1.215', 'rate' => '118080', 'making' => $making, 'wastage' => Wastage::percent('10')]);

        $this->assertAmounts(['gold_value' => '0', 'wastage_value' => '0', 'making_charge' => $expected, 'grand_total' => $expected], $q);
    }

    public function test_a_fixed_wastage_weight_is_billed_even_when_the_net_weight_is_zero(): void
    {
        // "fixed extra billable weight" is taken literally: 0.5 g = 0.5 / 0.01215 = 41.15226… point; × 123 = 5,061.7284… → 5,061.73
        // The caller decides not to configure a wastage for stone-only items.
        $q = $this->quote(['gross' => '1.215', 'stone' => '1.215', 'rate' => '118080', 'wastage' => Wastage::grams('0.5')]);

        $this->assertWeights(['net' => '0', 'wastage' => '0.5', 'billable' => '0.5'], $q);
        $this->assertAmounts(['gold_value' => '0', 'wastage_value' => '5061.73'], $q);
    }

    public function test_very_small_weights_are_priced_and_rounded_not_dropped(): void
    {
        // 1 point at 118,000 (122.9166…) and 1 point at 118,080 (exactly 123)
        $this->assertAmounts(['grand_total' => '122.92'], $this->quote(['gross' => Weight::fromPoint(1), 'rate' => '118000']));
        $this->assertAmounts(['grand_total' => '123.00'], $this->quote(['gross' => Weight::fromPoint(1), 'rate' => '118080']));
        // 0.00001 g at a very low rate of 100 per bhori: 100 × 0.00001 / 11.664 = 0.0000857 → rounds to 0.00 …
        $q = $this->quote(['gross' => '0.00001', 'rate' => '100']);
        $this->assertAmounts(['gold_value' => '0', 'grand_total' => '0'], $q);
        $this->assertSame('0', $q->effectivePricePerGram->toString());
    }

    public function test_a_directed_rounding_mode_turns_a_vanishing_amount_into_one_unit(): void
    {
        // … but 0.0000857 rounded UP (or toward +infinity) is 0.01
        foreach ([RoundingMode::Up, RoundingMode::Ceiling] as $mode) {
            $q = $this->quote(['gross' => '0.00001', 'rate' => '100', 'rounding' => new RoundingPolicy(moneyMode: $mode)]);
            $this->assertAmounts(['gold_value' => '0.01'], $q, $mode->value);
        }
        foreach ([RoundingMode::Down, RoundingMode::Floor, RoundingMode::HalfDown, RoundingMode::HalfEven] as $mode) {
            $q = $this->quote(['gross' => '0.00001', 'rate' => '100', 'rounding' => new RoundingPolicy(moneyMode: $mode)]);
            $this->assertAmounts(['gold_value' => '0'], $q, $mode->value);
        }
    }

    // ------------------------------------------------------------------ large values

    public function test_a_large_piece_with_every_charge(): void
    {
        // 500 g at 118,000:
        //   gold     = 59,000,000 / 11.664                = 5,058,299.0397… → 5,058,299.04
        //   wastage  = 3% of 500 g = 15 g: 15 × 118,000 / 11.664 = 1,770,000 / 11.664 = 151,748.9711… → 151,748.97
        //   making   = 500 g × 500                        = 250,000.00
        //   subtotal = 5,058,299.04 + 151,748.97 + 250,000.00 = 5,460,048.01
        $q = $this->quote([
            'gross' => '500', 'rate' => '118000',
            'wastage' => Wastage::percent('3'),
            'making' => MakingCharge::perGram('500'),
        ]);

        $this->assertWeights(['net' => '500', 'wastage' => '15', 'billable' => '515'], $q);
        $this->assertAmounts([
            'gold_value' => '5058299.04',
            'wastage_value' => '151748.97',
            'making_charge' => '250000.00',
            'subtotal' => '5460048.01',
            'grand_total' => '5460048.01',
        ], $q);
    }

    public function test_one_tonne_with_a_discount_stays_exact(): void
    {
        // gold 10,116,598,079.56; 10% off = 1,011,659,807.956 → 1,011,659,807.96; total = 9,104,938,271.60
        $q = $this->quote(['gross' => '1000000', 'rate' => '118000', 'discount' => Discount::percent('10')]);

        $this->assertAmounts(['gold_value' => '10116598079.56', 'discount' => '1011659807.96', 'grand_total' => '9104938271.60'], $q);
    }
}
