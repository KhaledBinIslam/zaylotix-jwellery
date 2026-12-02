<?php

namespace Tests\Unit\Gold\Pricing;

use App\Support\Gold\Pricing\Discount;
use App\Support\Gold\Pricing\MakingCharge;
use App\Support\Gold\Pricing\RoundingPolicy;
use App\Support\Gold\Pricing\TaxBase;
use App\Support\Gold\Pricing\TaxPolicy;
use App\Support\Gold\Pricing\Wastage;
use App\Support\Gold\Weight;
use App\Support\Math\RoundingMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Rounding: the money scale and mode applied to every line, and the optional final step with its own mode.
 * Expected values follow from the definition of each mode (see RoundingMode); worked out by hand.
 */
class RoundingBehaviourTest extends TestCase
{
    use BuildsPriceRequests;

    /** the seven modes in the order the expected-value rows below list them */
    private const MODE_ORDER = [
        RoundingMode::HalfUp, RoundingMode::HalfEven, RoundingMode::HalfDown, RoundingMode::Down,
        RoundingMode::Up, RoundingMode::Floor, RoundingMode::Ceiling,
    ];

    /** @param  list<string>  $perMode  one expected value per mode, in MODE_ORDER */
    private static function rowsPerMode(array $perMode, string $label): array
    {
        $rows = [];
        foreach (self::MODE_ORDER as $i => $mode) {
            $rows["{$label} / {$mode->value}"] = [$mode, $perMode[$i]];
        }

        return $rows;
    }

    // ------------------------------------------------------------------ a per-gram making charge at every kind of tie

    public static function perGramMakingAcrossModes(): array
    {
        // net 1 g at 116,640 (= 10,000.00 per gram), so per-gram making X is charged on exactly 1 g and equals X.
        $rows = [];
        foreach ([
            // an exact tie; the digit before it (4) is even → half-even stays down
            '12.345' => ['12.35', '12.34', '12.34', '12.34', '12.35', '12.34', '12.35'],
            // an exact tie; the digit before it (3) is odd → half-even goes up
            '12.335' => ['12.34', '12.34', '12.33', '12.33', '12.34', '12.33', '12.34'],
            // just ABOVE the midpoint: every "nearest" mode goes up
            '12.3451' => ['12.35', '12.35', '12.35', '12.34', '12.35', '12.34', '12.35'],
            // just BELOW the midpoint: every "nearest" mode goes down; Up and Ceiling still go up
            '12.3449' => ['12.34', '12.34', '12.34', '12.34', '12.35', '12.34', '12.35'],
        ] as $perGram => $perMode) {
            foreach (self::MODE_ORDER as $i => $mode) {
                $rows["{$perGram} / {$mode->value}"] = [$perGram, $mode, $perMode[$i]];
            }
        }

        return $rows;
    }

    #[DataProvider('perGramMakingAcrossModes')]
    public function test_every_mode_on_a_making_charge(string $perGram, RoundingMode $mode, string $expectedMaking): void
    {
        $q = $this->quote([
            'gross' => '1', 'rate' => '116640',
            'making' => MakingCharge::perGram($perGram),
            'rounding' => new RoundingPolicy(moneyMode: $mode),
        ]);

        $this->assertAmounts(['gold_value' => '10000.00', 'making_charge' => $expectedMaking], $q);
        $this->assertTrue($q->subtotal->eq($q->goldValue->add($q->makingCharge)), 'the subtotal is the sum of the printed lines');
    }

    // ------------------------------------------------------------------ the same modes on the gold value, the discount and the tax

    public static function goldValueAcrossModes(): array
    {
        // 10 g at 118,000 = 101,165.9807956… : not a tie, so only Up and Ceiling differ
        return self::rowsPerMode(['101165.98', '101165.98', '101165.98', '101165.98', '101165.99', '101165.98', '101165.99'], '10 g gold');
    }

    #[DataProvider('goldValueAcrossModes')]
    public function test_every_mode_on_the_gold_value(RoundingMode $mode, string $expected): void
    {
        $q = $this->quote(['gross' => '10', 'rate' => '118000', 'rounding' => new RoundingPolicy(moneyMode: $mode)]);

        $this->assertAmounts(['gold_value' => $expected, 'grand_total' => $expected], $q);
    }

    public static function discountTieAcrossModes(): array
    {
        // subtotal 1,000.50 (a flat making charge on a zero-weight job); 5% = 50.025, an exact tie
        $discounts = ['50.03', '50.02', '50.02', '50.02', '50.03', '50.02', '50.03'];
        // total = 1,000.50 − discount
        $totals = ['950.47', '950.48', '950.48', '950.48', '950.47', '950.48', '950.47'];
        $rows = [];
        foreach (self::MODE_ORDER as $i => $mode) {
            $rows[$mode->value] = [$mode, $discounts[$i], $totals[$i]];
        }

        return $rows;
    }

    #[DataProvider('discountTieAcrossModes')]
    public function test_every_mode_on_a_percentage_discount(RoundingMode $mode, string $expectedDiscount, string $expectedTotal): void
    {
        $q = $this->quote([
            'gross' => '0', 'making' => MakingCharge::fixed('1000.50'),
            'discount' => Discount::percent('5'),
            'rounding' => new RoundingPolicy(moneyMode: $mode),
        ]);

        $this->assertAmounts(['subtotal' => '1000.50', 'discount' => $expectedDiscount, 'grand_total' => $expectedTotal], $q);
    }

    public static function taxTieAcrossModes(): array
    {
        // taxable 1,000.50; 5% = 50.025, an exact tie; total = 1,000.50 + tax
        $taxes = ['50.03', '50.02', '50.02', '50.02', '50.03', '50.02', '50.03'];
        $totals = ['1050.53', '1050.52', '1050.52', '1050.52', '1050.53', '1050.52', '1050.53'];
        $rows = [];
        foreach (self::MODE_ORDER as $i => $mode) {
            $rows[$mode->value] = [$mode, $taxes[$i], $totals[$i]];
        }

        return $rows;
    }

    #[DataProvider('taxTieAcrossModes')]
    public function test_every_mode_on_the_tax(RoundingMode $mode, string $expectedTax, string $expectedTotal): void
    {
        $q = $this->quote([
            'gross' => '0', 'making' => MakingCharge::fixed('1000.50'),
            'tax' => TaxPolicy::exclusive('5', TaxBase::All),
            'rounding' => new RoundingPolicy(moneyMode: $mode),
        ]);

        $this->assertAmounts(['taxable_base' => '1000.50', 'tax' => $expectedTax, 'grand_total' => $expectedTotal], $q);
    }

    public function test_a_percentage_discount_tie_on_the_invoice_follows_the_mode(): void
    {
        // 5% of 156,889.90 = 7,844.495: half-up and half-even (the 9 before the 5 is odd) → .50; half-down, down, floor → .49
        $invoice = fn (RoundingMode $mode) => $this->quote([
            'gross' => Weight::fromBhoriAnaRattiPoint(1, 2, 3), 'rate' => '118080',
            'wastage' => Wastage::percent('8'), 'making' => MakingCharge::perBhori('6000'), 'stoneCharge' => '2500',
            'discount' => Discount::percent('5'), 'rounding' => new RoundingPolicy(moneyMode: $mode),
        ]);

        foreach ([
            [RoundingMode::HalfUp, '7844.50'], [RoundingMode::HalfEven, '7844.50'], [RoundingMode::HalfDown, '7844.49'],
            [RoundingMode::Down, '7844.49'], [RoundingMode::Up, '7844.50'], [RoundingMode::Floor, '7844.49'], [RoundingMode::Ceiling, '7844.50'],
        ] as [$mode, $expected]) {
            $this->assertAmounts(['discount' => $expected], $invoice($mode), $mode->value);
        }
    }

    // ------------------------------------------------------------------ money scale

    public function test_a_money_scale_of_zero_rounds_every_line_to_whole_taka(): void
    {
        // 10 g at 118,000 = 101,165.98 → 101,166
        // wastage 2.5% = 0.25 g = 2,529.1495 → 2,529
        // making 450 × 10 g = 4,500
        // subtotal = 101,166 + 2,529 + 4,500 = 108,195
        // discount 3% = 3,245.85 → 3,246; after = 104,949
        // tax 5% of 104,949 = 5,247.45 → 5,247; total = 110,196
        $q = $this->quote([
            'gross' => '10', 'rate' => '118000',
            'wastage' => Wastage::percent('2.5'), 'making' => MakingCharge::perGram('450'),
            'discount' => Discount::percent('3'), 'tax' => TaxPolicy::exclusive('5', TaxBase::All),
            'rounding' => new RoundingPolicy(moneyScale: 0),
        ]);

        $this->assertAmounts([
            'gold_value' => '101166', 'wastage_value' => '2529', 'making_charge' => '4500', 'subtotal' => '108195',
            'discount' => '3246', 'taxable_base' => '104949', 'tax' => '5247', 'grand_total' => '110196',
        ], $q);
        $this->assertSame(0, $q->moneyScale);
        foreach ([$q->goldValue, $q->wastageValue, $q->subtotal, $q->discount, $q->tax, $q->grandTotal] as $amount) {
            $this->assertSame(0, $amount->scale());
        }
    }

    public function test_a_money_scale_of_three_keeps_three_decimals(): void
    {
        // 10 g at 118,000 = 101,165.98079… → 101,165.981
        $q = $this->quote(['gross' => '10', 'rate' => '118000', 'rounding' => new RoundingPolicy(moneyScale: 3)]);

        $this->assertAmounts(['gold_value' => '101165.981', 'grand_total' => '101165.981'], $q);
        $this->assertSame(3, $q->moneyScale);
    }

    // ------------------------------------------------------------------ the final step and the round-off

    /**
     * The total is crafted exactly with a flat making charge on a zero-weight job:
     * total, step, step mode → grand total, round-off (= grand total − total).
     */
    public static function finalRounding(): array
    {
        return [
            // 1,234.56 to the nearest 1
            '1234.56 / step 1 / half-up' => ['1234.56', '1', RoundingMode::HalfUp, '1235.00', '0.44'],
            '1234.56 / step 1 / down' => ['1234.56', '1', RoundingMode::Down, '1234.00', '-0.56'],
            '1234.56 / step 1 / up' => ['1234.56', '1', RoundingMode::Up, '1235.00', '0.44'],
            // 1,234.56 / 5 = 246.912
            '1234.56 / step 5 / half-up' => ['1234.56', '5', RoundingMode::HalfUp, '1235.00', '0.44'],
            '1234.56 / step 5 / down' => ['1234.56', '5', RoundingMode::Down, '1230.00', '-4.56'],
            // 1,234.56 / 10 = 123.456
            '1234.56 / step 10 / half-up' => ['1234.56', '10', RoundingMode::HalfUp, '1230.00', '-4.56'],
            '1234.56 / step 10 / half-even' => ['1234.56', '10', RoundingMode::HalfEven, '1230.00', '-4.56'],
            '1234.56 / step 10 / half-down' => ['1234.56', '10', RoundingMode::HalfDown, '1230.00', '-4.56'],
            '1234.56 / step 10 / down' => ['1234.56', '10', RoundingMode::Down, '1230.00', '-4.56'],
            '1234.56 / step 10 / floor' => ['1234.56', '10', RoundingMode::Floor, '1230.00', '-4.56'],
            '1234.56 / step 10 / up' => ['1234.56', '10', RoundingMode::Up, '1240.00', '5.44'],
            '1234.56 / step 10 / ceiling' => ['1234.56', '10', RoundingMode::Ceiling, '1240.00', '5.44'],
            // 1,234.56 / 100 = 12.3456
            '1234.56 / step 100 / half-up' => ['1234.56', '100', RoundingMode::HalfUp, '1200.00', '-34.56'],
            // 1,234.56 / 0.5 = 2,469.12 → 2,469 → 1,234.50; up → 2,470 → 1,235.00
            '1234.56 / step 0.5 / half-up' => ['1234.56', '0.5', RoundingMode::HalfUp, '1234.50', '-0.06'],
            '1234.56 / step 0.5 / up' => ['1234.56', '0.5', RoundingMode::Up, '1235.00', '0.44'],
            // 1,234.56 / 0.05 = 24,691.2 → 24,691 → 1,234.55
            '1234.56 / step 0.05 / half-up' => ['1234.56', '0.05', RoundingMode::HalfUp, '1234.55', '-0.01'],
            // exact ties on the step: 1,232.50 / 5 = 246.5 and 1,237.50 / 5 = 247.5
            '1232.50 / step 5 / half-up' => ['1232.50', '5', RoundingMode::HalfUp, '1235.00', '2.50'],
            '1232.50 / step 5 / half-even' => ['1232.50', '5', RoundingMode::HalfEven, '1230.00', '-2.50'],
            '1232.50 / step 5 / half-down' => ['1232.50', '5', RoundingMode::HalfDown, '1230.00', '-2.50'],
            '1237.50 / step 5 / half-up' => ['1237.50', '5', RoundingMode::HalfUp, '1240.00', '2.50'],
            '1237.50 / step 5 / half-even' => ['1237.50', '5', RoundingMode::HalfEven, '1240.00', '2.50'],
            '1237.50 / step 5 / half-down' => ['1237.50', '5', RoundingMode::HalfDown, '1235.00', '-2.50'],
            // already a multiple of the step: nothing to round
            '1230.00 / step 10 / half-up' => ['1230.00', '10', RoundingMode::HalfUp, '1230.00', '0.00'],
            '1230.00 / step 10 / up' => ['1230.00', '10', RoundingMode::Up, '1230.00', '0.00'],
        ];
    }

    #[DataProvider('finalRounding')]
    public function test_the_final_step_and_the_round_off(string $total, string $step, RoundingMode $stepMode, string $expectedGrand, string $expectedRoundOff): void
    {
        $q = $this->quote([
            'gross' => '0', 'making' => MakingCharge::fixed($total),
            'rounding' => new RoundingPolicy(step: $step, stepMode: $stepMode),
        ]);

        $this->assertAmounts([
            'total_before_rounding' => $total,
            'round_off' => $expectedRoundOff,
            'grand_total' => $expectedGrand,
        ], $q);
        $this->assertTrue($q->totalBeforeRounding->add($q->roundOff)->eq($q->grandTotal), 'total + round-off = grand total');
    }

    public function test_rounding_down_gives_a_negative_round_off_that_reduces_the_invoice(): void
    {
        $q = $this->quote(['gross' => '0', 'making' => MakingCharge::fixed('1234.56'), 'rounding' => new RoundingPolicy(step: '10')]);

        $this->assertTrue($q->roundOff->isNegative());
        $this->assertTrue($q->grandTotal->lt($q->totalBeforeRounding));
        $this->assertSame('-4.56', $q->roundOff->toScale(2));
        $this->assertSame('-4.56', $q->lines()[7]['amount']->toString(), 'round_off line');
    }

    public function test_rounding_up_gives_a_positive_round_off(): void
    {
        // 1,234.56 / 2,000 = 0.617 → half-up goes to 1 → 2,000.00; round-off = 2,000.00 − 1,234.56 = +765.44
        $q = $this->quote(['gross' => '0', 'making' => MakingCharge::fixed('1234.56'), 'rounding' => new RoundingPolicy(step: '2000')]);

        $this->assertAmounts(['grand_total' => '2000.00', 'round_off' => '765.44'], $q);
    }

    public function test_no_step_means_no_round_off(): void
    {
        $q = $this->quote(['gross' => '0', 'making' => MakingCharge::fixed('1234.56')]);

        $this->assertAmounts(['total_before_rounding' => '1234.56', 'round_off' => '0', 'grand_total' => '1234.56'], $q);
        $this->assertNull(RoundingPolicy::default()->step);
    }

    public static function stepOnTheTraditionalInvoice(): array
    {
        // the invoice of DiscountAndTaxTest: 5% discount, 10% tax
        return [
            // making & wastage base: total 150,742.09
            'making+wastage / step 10' => [TaxBase::MakingAndWastage, '10', '150742.09', '150740.00', '-2.09'],
            'making+wastage / step 1' => [TaxBase::MakingAndWastage, '1', '150742.09', '150742.00', '-0.09'],
            'making+wastage / step 100' => [TaxBase::MakingAndWastage, '100', '150742.09', '150700.00', '-42.09'],
            // everything base: total 163,949.94 → nearest 10 is 163,950 (a small POSITIVE round-off)
            'all / step 10' => [TaxBase::All, '10', '163949.94', '163950.00', '0.06'],
        ];
    }

    #[DataProvider('stepOnTheTraditionalInvoice')]
    public function test_the_final_step_comes_after_discount_and_tax_and_leaves_the_lines_alone(TaxBase $base, string $step, string $total, string $expectedGrand, string $expectedRoundOff): void
    {
        $q = $this->quote([
            'gross' => Weight::fromBhoriAnaRattiPoint(1, 2, 3), 'rate' => '118080',
            'wastage' => Wastage::percent('8'), 'making' => MakingCharge::perBhori('6000'), 'stoneCharge' => '2500',
            'discount' => Discount::percent('5'), 'tax' => TaxPolicy::exclusive('10', $base),
            'rounding' => new RoundingPolicy(step: $step),
        ]);

        $this->assertAmounts([
            'subtotal' => '156889.90', 'discount' => '7844.50',
            'total_before_rounding' => $total, 'round_off' => $expectedRoundOff, 'grand_total' => $expectedGrand,
        ], $q);
    }

    public function test_the_step_mode_is_independent_of_the_money_mode(): void
    {
        // making 1,234.569: money mode DOWN keeps 1,234.56, then step 10 rounds UP to 1,240.00 (+5.44)
        $q = $this->quote([
            'gross' => '0', 'making' => MakingCharge::fixed('1234.569'),
            'rounding' => new RoundingPolicy(moneyMode: RoundingMode::Down, step: '10', stepMode: RoundingMode::Up),
        ]);
        $this->assertAmounts(['making_charge' => '1234.56', 'grand_total' => '1240.00', 'round_off' => '5.44'], $q);

        // the same making with money mode HALF-UP is 1,234.57, and a half-up step goes DOWN to 1,230.00 (−4.57)
        $q = $this->quote([
            'gross' => '0', 'making' => MakingCharge::fixed('1234.569'),
            'rounding' => new RoundingPolicy(moneyMode: RoundingMode::HalfUp, step: '10', stepMode: RoundingMode::HalfUp),
        ]);
        $this->assertAmounts(['making_charge' => '1234.57', 'grand_total' => '1230.00', 'round_off' => '-4.57'], $q);
    }

    public function test_a_step_works_with_a_money_scale_of_zero(): void
    {
        // whole-taka lines, step 5: 1,234 / 5 = 246.8 → 247 → 1,235 (+1);   1,232 / 5 = 246.4 → 246 → 1,230 (−2)
        $up = $this->quote(['gross' => '0', 'making' => MakingCharge::fixed('1234'), 'rounding' => new RoundingPolicy(moneyScale: 0, step: '5')]);
        $down = $this->quote(['gross' => '0', 'making' => MakingCharge::fixed('1232'), 'rounding' => new RoundingPolicy(moneyScale: 0, step: '5')]);

        $this->assertAmounts(['grand_total' => '1235', 'round_off' => '1'], $up);
        $this->assertAmounts(['grand_total' => '1230', 'round_off' => '-2'], $down);
    }
}
