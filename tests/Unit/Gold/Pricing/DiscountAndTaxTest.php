<?php

namespace Tests\Unit\Gold\Pricing;

use App\Support\Gold\Pricing\Discount;
use App\Support\Gold\Pricing\MakingCharge;
use App\Support\Gold\Pricing\PriceBreakdown;
use App\Support\Gold\Pricing\TaxBase;
use App\Support\Gold\Pricing\TaxPolicy;
use App\Support\Gold\Pricing\Wastage;
use App\Support\Gold\Weight;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Discount and tax. All numbers worked out by hand.
 *
 * THE INVOICE used by most tests:
 *   1 bhori 2 ana 3 ratti = 1,110 point = 13.4865 g of 22K at 118,080 per bhori (= exactly 123.00 per point)
 *     gold        = 1,110 × 123                         = 136,530.00
 *     wastage 8%  = 1.07892 g = 88.8 point × 123        =  10,922.40
 *     making      = 6,000 per bhori × 1,110 / 960       =   6,937.50
 *     stones                                            =   2,500.00
 *     subtotal    = 136,530.00 + 10,922.40 + 6,937.50 + 2,500.00 = 156,889.90
 *
 * TAX RULE under test: the discount is spread proportionally over the subtotal, so a component C
 * carries  C × (subtotal − discount) / subtotal.  The tax rate then applies to that, rounded.
 */
class DiscountAndTaxTest extends TestCase
{
    use BuildsPriceRequests;

    private function invoice(array $options = []): PriceBreakdown
    {
        return $this->quote($options + [
            'gross' => Weight::fromBhoriAnaRattiPoint(1, 2, 3),
            'rate' => '118080',
            'wastage' => Wastage::percent('8'),
            'making' => MakingCharge::perBhori('6000'),
            'stoneCharge' => '2500',
        ]);
    }

    public function test_the_invoice_without_discount_or_tax(): void
    {
        $this->assertAmounts([
            'gold_value' => '136530.00',
            'wastage_value' => '10922.40',
            'making_charge' => '6937.50',
            'stone_charge' => '2500.00',
            'subtotal' => '156889.90',
            'discount' => '0',
            'tax' => '0',
            'round_off' => '0',
            'grand_total' => '156889.90',
        ], $this->invoice());
    }

    // ------------------------------------------------------------------ discount

    public static function discounts(): array
    {
        return [
            'none' => [Discount::none(), '0.00', '156889.90'],
            'fixed 0' => [Discount::fixed('0'), '0.00', '156889.90'],
            'percent 0' => [Discount::percent('0'), '0.00', '156889.90'],
            // 156,889.90 − 2,000.00
            'fixed 2,000' => [Discount::fixed('2000'), '2000.00', '154889.90'],
            'the smallest fixed discount' => [Discount::fixed('0.01'), '0.01', '156889.89'],
            // 10% of 156,889.90 = 15,688.99; 156,889.90 − 15,688.99 = 141,200.91
            'percent 10' => [Discount::percent('10'), '15688.99', '141200.91'],
            // 5% of 156,889.90 = 7,844.495 — an exact tie → half-up → 7,844.50; 156,889.90 − 7,844.50 = 149,045.40
            'percent 5, a tie' => [Discount::percent('5'), '7844.50', '149045.40'],
            // 12.5% = 156,889.90 / 8 = 19,611.2375 → 19,611.24; 156,889.90 − 19,611.24 = 137,278.66
            'percent 12.5' => [Discount::percent('12.5'), '19611.24', '137278.66'],
            // the whole subtotal, as a percentage and as an amount
            'percent 100' => [Discount::percent('100'), '156889.90', '0.00'],
            'fixed = subtotal' => [Discount::fixed('156889.90'), '156889.90', '0.00'],
        ];
    }

    #[DataProvider('discounts')]
    public function test_discount_comes_off_the_subtotal(Discount $discount, string $expectedDiscount, string $expectedTotal): void
    {
        $q = $this->invoice(['discount' => $discount]);

        $this->assertAmounts(['subtotal' => '156889.90', 'discount' => $expectedDiscount, 'grand_total' => $expectedTotal], $q);
    }

    public function test_a_fixed_discount_is_rounded_to_the_money_scale(): void
    {
        $this->assertAmounts(['discount' => '2000.01'], $this->invoice(['discount' => Discount::fixed('2000.005')]), 'a tie goes up');
        $this->assertAmounts(['discount' => '2000.00'], $this->invoice(['discount' => Discount::fixed('2000.004')]));
        $this->assertAmounts(['discount' => '2000.00'], $this->invoice(['discount' => Discount::fixed('1999.995')]), 'a tie goes up, to 2,000.00');
    }

    public function test_a_discount_larger_than_the_subtotal_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot exceed the subtotal');
        $this->invoice(['discount' => Discount::fixed('156889.91')]);
    }

    public function test_any_discount_on_a_zero_subtotal_is_rejected_but_a_zero_one_is_fine(): void
    {
        $q = $this->quote(['gross' => '0', 'discount' => Discount::fixed('0')]);
        $this->assertAmounts(['subtotal' => '0', 'discount' => '0', 'grand_total' => '0'], $q);

        $this->assertAmounts(['discount' => '0'], $this->quote(['gross' => '0', 'discount' => Discount::percent('100')]), '100% of nothing is nothing');

        $this->expectException(InvalidArgumentException::class);
        $this->quote(['gross' => '0', 'discount' => Discount::fixed('0.01')]);
    }

    // ------------------------------------------------------------------ tax: bases, no discount

    public static function taxBasesWithoutDiscount(): array
    {
        return [
            // everything: 156,889.90 × 10% = 15,688.99
            'all' => [TaxBase::All, '156889.90', '15688.99', '172578.89'],
            // making + wastage = 6,937.50 + 10,922.40 = 17,859.90 × 10% = 1,785.99
            'making and wastage' => [TaxBase::MakingAndWastage, '17859.90', '1785.99', '158675.89'],
            // making only = 6,937.50 × 10% = 693.75
            'making only' => [TaxBase::MakingOnly, '6937.50', '693.75', '157583.65'],
        ];
    }

    #[DataProvider('taxBasesWithoutDiscount')]
    public function test_each_tax_base_without_a_discount(TaxBase $base, string $expectedBase, string $expectedTax, string $expectedTotal): void
    {
        $q = $this->invoice(['tax' => TaxPolicy::exclusive('10', $base)]);

        $this->assertAmounts(['subtotal' => '156889.90', 'taxable_base' => $expectedBase, 'tax' => $expectedTax, 'grand_total' => $expectedTotal], $q);
        $this->assertSame('10', $q->taxRatePercent->toString());
        $this->assertSame($base, $q->taxBase);
    }

    // ------------------------------------------------------------------ tax: the discount is spread proportionally

    public static function taxBasesWithAFivePercentDiscount(): array
    {
        // discount = 7,844.50 (5% = 7,844.495, a tie, half-up) → subtotal after discount 149,045.40
        return [
            // everything after discount: 149,045.40; 10% = 14,904.54
            'all' => [TaxBase::All, '149045.40', '14904.54', '163949.94'],
            // 17,859.90 × 149,045.40 / 156,889.90 = 16,966.9044… → 16,966.90; 10% = 1,696.69
            // (a flat 95% would give 16,966.905 and round UP to …91: the spread uses the discount actually granted)
            'making and wastage' => [TaxBase::MakingAndWastage, '16966.90', '1696.69', '150742.09'],
            // 6,937.50 × 149,045.40 / 156,889.90 = 6,590.6247… → 6,590.62; 10% = 659.062 → 659.06
            // (a flat 95% would give 6,590.625 and round UP to …63)
            'making only' => [TaxBase::MakingOnly, '6590.62', '659.06', '149704.46'],
        ];
    }

    #[DataProvider('taxBasesWithAFivePercentDiscount')]
    public function test_each_tax_base_with_the_discount_spread_proportionally(TaxBase $base, string $expectedBase, string $expectedTax, string $expectedTotal): void
    {
        $q = $this->invoice(['discount' => Discount::percent('5'), 'tax' => TaxPolicy::exclusive('10', $base)]);

        $this->assertAmounts([
            'subtotal' => '156889.90',
            'discount' => '7844.50',
            'taxable_base' => $expectedBase,
            'tax' => $expectedTax,
            'total_before_rounding' => $expectedTotal,
            'grand_total' => $expectedTotal,
        ], $q);
    }

    public static function halfOffBases(): array
    {
        // GOLD: 1 bhori at 118,080 = 118,080.00;  WASTAGE: 1 ana = 0.729 g = 60 point × 123 = 7,380.00;  MAKING: 11,920.00 flat
        // subtotal = 118,080.00 + 7,380.00 + 11,920.00 = 137,380.00;  discount = 68,690.00 — EXACTLY half
        // so every component carries half of itself, whichever base is used
        return [
            // (11,920 + 7,380) / 2 = 9,650.00; 10% = 965.00; total = 68,690.00 + 965.00
            'making and wastage' => [TaxBase::MakingAndWastage, '9650.00', '965.00', '69655.00'],
            // 11,920 / 2 = 5,960.00; 10% = 596.00; total = 68,690.00 + 596.00
            'making only' => [TaxBase::MakingOnly, '5960.00', '596.00', '69286.00'],
            // 137,380 / 2 = 68,690.00; 10% = 6,869.00; total = 68,690.00 + 6,869.00
            'all' => [TaxBase::All, '68690.00', '6869.00', '75559.00'],
        ];
    }

    #[DataProvider('halfOffBases')]
    public function test_a_half_price_sale_halves_the_taxable_making_and_wastage_too(TaxBase $base, string $expectedBase, string $expectedTax, string $expectedTotal): void
    {
        $q = $this->quote([
            'gross' => '11.664', 'rate' => '118080',
            'wastage' => Wastage::grams('0.729'),
            'making' => MakingCharge::fixed('11920'),
            'discount' => Discount::fixed('68690'),
            'tax' => TaxPolicy::exclusive('10', $base),
        ]);

        $this->assertAmounts([
            'gold_value' => '118080.00', 'wastage_value' => '7380.00', 'making_charge' => '11920.00', 'subtotal' => '137380.00',
            'taxable_base' => $expectedBase, 'tax' => $expectedTax, 'grand_total' => $expectedTotal,
        ], $q);
    }

    public function test_making_only_tax_on_a_half_price_sale_is_half_of_what_it_would_be_without_the_discount(): void
    {
        // 11,920.00 making; no wastage. subtotal 118,080.00 + 11,920.00 = 130,000.00; discount 65,000.00 (half)
        $discounted = $this->quote([
            'gross' => '11.664', 'rate' => '118080', 'making' => MakingCharge::fixed('11920'),
            'discount' => Discount::fixed('65000'), 'tax' => TaxPolicy::exclusive('10', TaxBase::MakingOnly),
        ]);
        $full = $this->quote([
            'gross' => '11.664', 'rate' => '118080', 'making' => MakingCharge::fixed('11920'),
            'tax' => TaxPolicy::exclusive('10', TaxBase::MakingOnly),
        ]);

        // full price: 10% of 11,920.00 = 1,192.00;  half price: 10% of 5,960.00 = 596.00;  total = 65,000.00 + 596.00
        $this->assertAmounts(['subtotal' => '130000.00', 'taxable_base' => '11920.00', 'tax' => '1192.00'], $full);
        $this->assertAmounts(['subtotal' => '130000.00', 'taxable_base' => '5960.00', 'tax' => '596.00', 'grand_total' => '65596.00'], $discounted);
    }

    public function test_a_fixed_discount_is_taxed_after_it_is_taken_off(): void
    {
        // (156,889.90 − 2,000.00) = 154,889.90; 10% = 15,488.99; total = 154,889.90 + 15,488.99
        $q = $this->invoice(['discount' => Discount::fixed('2000'), 'tax' => TaxPolicy::exclusive('10', TaxBase::All)]);

        $this->assertAmounts(['taxable_base' => '154889.90', 'tax' => '15488.99', 'grand_total' => '170378.89'], $q);
    }

    public static function everyBase(): array
    {
        return ['all' => [TaxBase::All], 'making and wastage' => [TaxBase::MakingAndWastage], 'making only' => [TaxBase::MakingOnly]];
    }

    #[DataProvider('everyBase')]
    public function test_a_full_discount_leaves_nothing_to_tax(TaxBase $base): void
    {
        $q = $this->invoice(['discount' => Discount::percent('100'), 'tax' => TaxPolicy::exclusive('10', $base)]);

        $this->assertAmounts(['subtotal' => '156889.90', 'discount' => '156889.90', 'taxable_base' => '0', 'tax' => '0', 'grand_total' => '0'], $q);
    }

    #[DataProvider('everyBase')]
    public function test_a_zero_rate_means_no_tax_whatever_the_base(TaxBase $base): void
    {
        $q = $this->invoice(['discount' => Discount::percent('5'), 'tax' => TaxPolicy::exclusive('0', $base)]);

        $this->assertAmounts(['tax' => '0', 'grand_total' => '149045.40'], $q);
        $this->assertSame('0', $q->taxRatePercent->toString());
    }

    #[DataProvider('everyBase')]
    public function test_a_zero_subtotal_has_no_taxable_base_and_no_division_by_zero(TaxBase $base): void
    {
        $q = $this->quote(['gross' => '0', 'tax' => TaxPolicy::exclusive('10', $base)]);

        $this->assertAmounts(['subtotal' => '0', 'taxable_base' => '0', 'tax' => '0', 'grand_total' => '0'], $q);
    }

    public function test_a_tax_rate_with_decimals(): void
    {
        // making only, no discount: 6,937.50 × 7.5% = 520.3125 → 520.31; total = 156,889.90 + 520.31
        $q = $this->invoice(['tax' => TaxPolicy::exclusive('7.5', TaxBase::MakingOnly)]);

        $this->assertAmounts(['taxable_base' => '6937.50', 'tax' => '520.31', 'grand_total' => '157410.21'], $q);
    }

    public function test_no_tax_policy_means_no_tax_there_is_no_built_in_rate(): void
    {
        $withNone = $this->invoice(['tax' => TaxPolicy::none()]);
        $withDefault = $this->invoice();

        $this->assertAmounts(['tax' => '0', 'grand_total' => '156889.90'], $withNone);
        $this->assertAmounts(['tax' => '0', 'grand_total' => '156889.90'], $withDefault);
        $this->assertTrue($withDefault->taxRatePercent->isZero());
    }

    public static function discountsAndBasesGrid(): array
    {
        $rows = [];
        foreach ([TaxBase::All, TaxBase::MakingAndWastage, TaxBase::MakingOnly] as $base) {
            foreach (['0', '5', '33.33', '50', '99.99', '100'] as $percent) {
                $rows["{$base->value} / {$percent}% off"] = [$base, $percent];
            }
        }

        return $rows;
    }

    #[DataProvider('discountsAndBasesGrid')]
    public function test_the_taxable_base_is_never_negative_and_never_more_than_what_remains_after_discount(TaxBase $base, string $percent): void
    {
        $q = $this->invoice(['discount' => Discount::percent($percent), 'tax' => TaxPolicy::exclusive('10', $base)]);

        $this->assertFalse($q->taxableBase->isNegative());
        $this->assertTrue($q->taxableBase->lte($q->subtotal->sub($q->discount)), "{$base->value} {$percent}%");
        $this->assertFalse($q->tax->isNegative());
    }
}
