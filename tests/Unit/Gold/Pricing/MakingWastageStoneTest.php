<?php

namespace Tests\Unit\Gold\Pricing;

use App\Support\Gold\Pricing\MakingCharge;
use App\Support\Gold\Pricing\RoundingPolicy;
use App\Support\Gold\Pricing\Wastage;
use App\Support\Gold\Weight;
use App\Support\Math\RoundingMode;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Making charge, wastage and stones. All numbers worked out by hand.
 *
 * The base piece used by most tests: net 1 bhori 2 ana 3 ratti = 960 + 120 + 30 = 1,110 point = 13.4865 g
 * at 118,080 per bhori = exactly 123.00 per point, so the gold line is 1,110 × 123 = 136,530.00.
 */
class MakingWastageStoneTest extends TestCase
{
    use BuildsPriceRequests;

    private function base(array $options = []): array
    {
        return $options + ['gross' => Weight::fromBhoriAnaRattiPoint(1, 2, 3), 'rate' => '118080'];
    }

    // ------------------------------------------------------------------ making charge

    public static function makingCharges(): array
    {
        return [
            'none' => [MakingCharge::none(), '0.00', '136530.00'],
            // 13.4865 g × 400 = 5,394.6
            'per gram' => [MakingCharge::perGram('400'), '5394.60', '141924.60'],
            // 13.4865 × 450 = 6,068.925 — an exact tie at 2 decimals → half-up goes away from zero → 6,068.93
            'per gram, an exact tie' => [MakingCharge::perGram('450'), '6068.93', '142598.93'],
            // 1,110 / 960 = 1.15625 bhori × 6,000 = 6,937.5
            'per bhori' => [MakingCharge::perBhori('6000'), '6937.50', '143467.50'],
            'fixed' => [MakingCharge::fixed('7500'), '7500.00', '144030.00'],
            // 12% of 136,530.00 = 16,383.6
            'percent of gold' => [MakingCharge::percentOfGold('12'), '16383.60', '152913.60'],
            // 7.5% of 136,530.00 = 10,239.75
            'percent of gold with decimals' => [MakingCharge::percentOfGold('7.5'), '10239.75', '146769.75'],
            'zero percent' => [MakingCharge::percentOfGold('0'), '0.00', '136530.00'],
            'zero per gram' => [MakingCharge::perGram('0'), '0.00', '136530.00'],
        ];
    }

    #[DataProvider('makingCharges')]
    public function test_each_making_charge_type(MakingCharge $making, string $expectedMaking, string $expectedTotal): void
    {
        $q = $this->quote($this->base(['making' => $making]));

        $this->assertAmounts([
            'gold_value' => '136530.00',
            'making_charge' => $expectedMaking,
            'subtotal' => $expectedTotal,
            'grand_total' => $expectedTotal,
        ], $q);
    }

    public function test_per_bhori_making_charges_the_exact_fraction_of_a_bhori(): void
    {
        // a whole bhori and a half bhori
        $this->assertAmounts(['making_charge' => '6000.00'], $this->quote(['gross' => '11.664', 'making' => MakingCharge::perBhori('6000')]));
        $this->assertAmounts(['making_charge' => '3000.00'], $this->quote(['gross' => '5.832', 'making' => MakingCharge::perBhori('6000')]));
        // one point is 1/960 bhori: 6,000 / 960 = 6.25 exactly
        $this->assertAmounts(['making_charge' => '6.25'], $this->quote(['gross' => Weight::fromPoint(1), 'making' => MakingCharge::perBhori('6000')]));
        // 10 g: 10 × 6,000 / 11.664 = 60,000 / 11.664 = 5,144.0329… (11.664 × 5,144 = 59,999.616; remainder 0.384 → 0.0329)
        $this->assertAmounts(['making_charge' => '5144.03'], $this->quote(['gross' => '10', 'making' => MakingCharge::perBhori('6000')]));
    }

    public function test_per_bhori_and_per_gram_agree_when_the_rates_are_equivalent(): void
    {
        // 11,664 per bhori is exactly 1,000 per gram (11,664 / 11.664) — over 25 g that is 25,000 either way
        $perGram = $this->quote(['gross' => '25', 'making' => MakingCharge::perGram('1000')]);
        $perBhori = $this->quote(['gross' => '25', 'making' => MakingCharge::perBhori('11664')]);

        $this->assertAmounts(['making_charge' => '25000.00'], $perGram);
        $this->assertAmounts(['making_charge' => '25000.00'], $perBhori);
    }

    public function test_percent_of_gold_is_taken_from_the_printed_gold_line_not_the_unrounded_value(): void
    {
        // 1 g at 118,000: the gold line prints as 10,116.60 (exactly 10,116.598079…).
        // 2.5% of the PRINTED line = 252.915 → half-up 252.92, so a customer with a calculator reproduces it.
        // (2.5% of the unrounded 10,116.598079… would be 252.9149… → 252.91.)
        $q = $this->quote(['gross' => '1', 'making' => MakingCharge::percentOfGold('2.5')]);

        $this->assertAmounts(['gold_value' => '10116.60', 'making_charge' => '252.92', 'subtotal' => '10369.52'], $q);
    }

    public function test_weight_based_making_is_charged_on_the_net_weight_only(): void
    {
        // gross 14.7015 g = 1,210 point; stones 1.215 g = 100 point; net 1,110 point = 13.4865 g.
        // Wastage 8% = 1.07892 g, so billable = 14.56542 g. Making must ignore both the stones and the wastage:
        //   per gram 400  → 13.4865 × 400            = 5,394.60   (on gross it would be 5,880.60; on billable 5,826.168)
        //   per bhori 6,000 → 1,110/960 × 6,000      = 6,937.50   (on billable it would be 7,492.50)
        //   12% of gold   → 12% × 136,530.00         = 16,383.60  (gold is the net weight's)
        $options = ['gross' => '14.7015', 'stone' => '1.215', 'rate' => '118080', 'wastage' => Wastage::percent('8')];

        $this->assertAmounts(['making_charge' => '5394.60'], $this->quote($options + ['making' => MakingCharge::perGram('400')]));
        $this->assertAmounts(['making_charge' => '6937.50'], $this->quote($options + ['making' => MakingCharge::perBhori('6000')]));
        $this->assertAmounts(['making_charge' => '16383.60'], $this->quote($options + ['making' => MakingCharge::percentOfGold('12')]));
    }

    // ------------------------------------------------------------------ wastage

    public static function wastagesOnTheBasePiece(): array
    {
        return [
            //                      wastage weight   billable weight   wastage value   subtotal = 136,530.00 + value
            'none' => [Wastage::none(), '0', '13.4865', '0.00', '136530.00'],
            'zero percent' => [Wastage::percent('0'), '0', '13.4865', '0.00', '136530.00'],
            'zero grams' => [Wastage::grams('0'), '0', '13.4865', '0.00', '136530.00'],
            // 8% of 13.4865 = 1.07892 g = 88.8 point → 88.8 × 123 = 10,922.40; subtotal 147,452.40
            '8 percent' => [Wastage::percent('8'), '1.07892', '14.56542', '10922.40', '147452.40'],
            // 6.25% = 1 ana per bhori: 6.25% of 1,110 point = 69.375 point × 123 = 8,533.125 — an exact tie → half-up 8,533.13; subtotal 145,063.13
            '6.25 percent (1 ana per bhori)' => [Wastage::percent('6.25'), '0.84290625', '14.32940625', '8533.13', '145063.13'],
            // 0.729 g = 60 point → 60 × 123 = 7,380.00; subtotal 143,910.00
            '0.729 g' => [Wastage::grams('0.729'), '0.729', '14.2155', '7380.00', '143910.00'],
            // the same, given as 1 ana
            '1 ana as a Weight' => [Wastage::grams(Weight::fromAna(1)), '0.729', '14.2155', '7380.00', '143910.00'],
            // 1 ratti = 10 point → 1,230.00; subtotal 137,760.00
            '1 ratti as a Weight' => [Wastage::grams(Weight::fromRatti(1)), '0.1215', '13.608', '1230.00', '137760.00'],
        ];
    }

    #[DataProvider('wastagesOnTheBasePiece')]
    public function test_wastage_adds_billable_weight_priced_at_the_gold_rate(
        Wastage $wastage,
        string $expectedWeight,
        string $expectedBillable,
        string $expectedValue,
        string $expectedSubtotal,
    ): void {
        $q = $this->quote($this->base(['wastage' => $wastage]));

        $this->assertWeights(['net' => '13.4865', 'wastage' => $expectedWeight, 'billable' => $expectedBillable], $q);
        $this->assertAmounts(['gold_value' => '136530.00', 'wastage_value' => $expectedValue, 'subtotal' => $expectedSubtotal], $q);
    }

    public static function wastagesOnTenGrams(): array
    {
        return [
            // 2.5% of 10 g = 0.25 g; 0.25 × 118,000 / 11.664 = 29,500 / 11.664 = 2,529.1495… → 2,529.15
            '2.5 percent' => [Wastage::percent('2.5'), '0.25', '10.25', '2529.15'],
            // 0.5 g × 118,000 / 11.664 = 59,000 / 11.664 = 5,058.2990… → 5,058.30
            '0.5 g' => [Wastage::grams('0.5'), '0.5', '10.5', '5058.30'],
            // 100% doubles the billable weight and is exactly the gold value again
            '100 percent' => [Wastage::percent('100'), '10', '20', '101165.98'],
            // 12.5% of 10 g = 1.25 g; 1.25 × 118,000 / 11.664 = 12,645.7475… → 12,645.75
            '12.5 percent' => [Wastage::percent('12.5'), '1.25', '11.25', '12645.75'],
        ];
    }

    #[DataProvider('wastagesOnTenGrams')]
    public function test_wastage_on_a_weight_that_does_not_divide_evenly(Wastage $wastage, string $expectedWeight, string $expectedBillable, string $expectedValue): void
    {
        $q = $this->quote(['gross' => '10', 'rate' => '118000', 'wastage' => $wastage]);

        $this->assertWeights(['net' => '10', 'wastage' => $expectedWeight, 'billable' => $expectedBillable], $q);
        $this->assertAmounts(['gold_value' => '101165.98', 'wastage_value' => $expectedValue], $q);
    }

    public function test_the_wastage_weight_is_not_rounded_before_it_is_priced(): void
    {
        // net 7.123 g at 118,080; wastage 2.75% = 7.123 × 2.75 / 100 = 19.58825 / 100 = 0.1958825 g (7 decimals).
        // In points: 0.1958825 / 0.01215 = 16.12201… × 123 = 1,983.008… → 1,983.01.
        // Had the weight been cut to the 5 decimals of a persisted weight (0.19588 g) it would price at 1,982.98.
        $q = $this->quote(['gross' => '7.123', 'rate' => '118080', 'wastage' => Wastage::percent('2.75')]);

        $this->assertWeights(['wastage' => '0.1958825', 'billable' => '7.3188825'], $q);
        // gold: 7.123 g = 586.2551… point × 123 = 72,109.38
        $this->assertAmounts(['gold_value' => '72109.38', 'wastage_value' => '1983.01'], $q);
    }

    public function test_each_line_is_rounded_on_its_own_and_the_subtotal_adds_the_printed_lines(): void
    {
        // rate 1,166.40 per bhori = exactly 100 per gram.
        //   gold    = 0.10004 g × 100 = 10.004 → 10.00
        //   wastage = 0.05004 g × 100 =  5.004 →  5.00
        // The invoice shows 10.00 + 5.00 = 15.00. Pricing the 0.15008 g in one go would give 15.008 → 15.01,
        // but that figure appears nowhere on the invoice, so it must not be the total.
        $q = $this->quote(['gross' => '0.10004', 'rate' => '1166.40', 'wastage' => Wastage::grams('0.05004')]);

        $this->assertWeights(['billable' => '0.15008'], $q);
        $this->assertAmounts(['gold_value' => '10.00', 'wastage_value' => '5.00', 'subtotal' => '15.00', 'grand_total' => '15.00'], $q);
    }

    public function test_wastage_is_billed_at_the_rate_of_the_same_purity(): void
    {
        // 1 g at 116,640 (= 10,000 per gram) with 5% wastage → 0.05 g × 10,000 = 500.00
        $q = $this->quote(['gross' => '1', 'rate' => '116640', 'wastage' => Wastage::percent('5')]);

        $this->assertAmounts(['gold_value' => '10000.00', 'wastage_value' => '500.00', 'subtotal' => '10500.00'], $q);
    }

    // ------------------------------------------------------------------ stones

    public function test_net_weight_is_gross_minus_stone_and_only_the_net_weight_is_priced_as_gold(): void
    {
        // gross 14.7015 g (1,210 point) − stones 1.215 g (100 point) = 13.4865 g (1,110 point) → 136,530.00
        // the stones are charged separately: 12,000.00
        $q = $this->quote(['gross' => '14.7015', 'stone' => '1.215', 'rate' => '118080', 'stoneCharge' => '12000']);

        $this->assertWeights(['gross' => '14.7015', 'stone' => '1.215', 'net' => '13.4865', 'billable' => '13.4865'], $q);
        $this->assertAmounts(['gold_value' => '136530.00', 'stone_charge' => '12000.00', 'subtotal' => '148530.00'], $q);
    }

    public function test_stone_weight_never_reaches_the_price_by_itself(): void
    {
        // the same net weight, once with stones and once without: the gold line is identical
        $withStones = $this->quote(['gross' => '14.7015', 'stone' => '1.215', 'rate' => '118080']);
        $without = $this->quote(['gross' => '13.4865', 'rate' => '118080']);

        $this->assertTrue($withStones->goldValue->eq($without->goldValue));
        $this->assertTrue($withStones->grandTotal->eq($without->grandTotal));
    }

    public function test_the_stone_charge_is_added_to_the_subtotal_as_given(): void
    {
        $q = $this->quote(['gross' => '1', 'rate' => '116640', 'stoneCharge' => '3250.50']);

        $this->assertAmounts(['gold_value' => '10000.00', 'stone_charge' => '3250.50', 'subtotal' => '13250.50'], $q);
    }

    public function test_the_stone_charge_is_rounded_to_the_money_scale_like_every_other_line(): void
    {
        // 3,250.005 is an exact tie at 2 decimals
        $this->assertAmounts(['stone_charge' => '3250.01'], $this->quote(['gross' => '0', 'stoneCharge' => '3250.005']));
        $this->assertAmounts(['stone_charge' => '3250.00'], $this->quote([
            'gross' => '0', 'stoneCharge' => '3250.005', 'rounding' => new RoundingPolicy(moneyMode: RoundingMode::HalfEven),
        ]));
        $this->assertAmounts(['stone_charge' => '3250.00'], $this->quote([
            'gross' => '0', 'stoneCharge' => '3250.005', 'rounding' => new RoundingPolicy(moneyMode: RoundingMode::Down),
        ]));
    }

    public function test_a_stone_heavier_than_the_piece_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot exceed gross weight');
        $this->quote(['gross' => '5', 'stone' => '5.00001']);
    }

    public function test_a_stone_exactly_as_heavy_as_the_piece_is_allowed(): void
    {
        $q = $this->quote(['gross' => '5', 'stone' => '5', 'stoneCharge' => '800']);

        $this->assertWeights(['net' => '0'], $q);
        $this->assertAmounts(['gold_value' => '0', 'subtotal' => '800.00'], $q);
        $this->assertNull($q->effectivePricePerGram);
    }

    public function test_net_weight_is_exact_for_five_decimal_weights(): void
    {
        // 12.34567 − 2.00001 = 10.34566, with no float drift
        $q = $this->quote(['gross' => '12.34567', 'stone' => '2.00001']);

        $this->assertWeights(['net' => '10.34566'], $q);
    }
}
