<?php

namespace Tests\Unit\Gold\Pricing;

use App\Support\Gold\Pricing\Discount;
use App\Support\Gold\Pricing\DiscountType;
use App\Support\Gold\Pricing\GoldPriceCalculator;
use App\Support\Gold\Pricing\MakingCharge;
use App\Support\Gold\Pricing\MakingChargeType;
use App\Support\Gold\Pricing\PriceBreakdown;
use App\Support\Gold\Pricing\PriceRequest;
use App\Support\Gold\Pricing\RoundingPolicy;
use App\Support\Gold\Pricing\TaxBase;
use App\Support\Gold\Pricing\TaxPolicy;
use App\Support\Gold\Pricing\Wastage;
use App\Support\Gold\Pricing\WastageType;
use App\Support\Gold\Purity;
use App\Support\Gold\Weight;
use App\Support\Math\Decimal;
use App\Support\Math\RoundingMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Properties that must hold for ANY valid request, checked over seeded random requests.
 *
 * The rounding checks are deliberately independent of the implementation's own division: a value R is the
 * correct rounding of N / D when (N − R × D), computed with exact MULTIPLICATION only, lies in the interval
 * the rounding mode allows — so the checker shares no arithmetic path with the code under test.
 */
class PricingInvariantsTest extends TestCase
{
    use BuildsPriceRequests;

    protected function tearDown(): void
    {
        mt_srand(); // do not leave a fixed seed behind for tests that run after these (Faker, etc.)
        parent::tearDown();
    }

    // ------------------------------------------------------------------ random requests

    public function test_the_invoice_adds_up_and_every_line_is_correctly_rounded_over_300_random_requests(): void
    {
        mt_srand(20261129);
        $seen = [];

        for ($i = 0; $i < 300; $i++) {
            $request = $this->randomRequest();
            $q = GoldPriceCalculator::quote($request);

            $this->assertInvoiceIsConsistent($request, $q, "random request #{$i}");

            foreach ([
                'wastage:'.$request->wastage->type->value,
                'making:'.$request->makingCharge->type->value,
                'discount:'.$request->discount->type->value,
                'tax:'.$request->taxPolicy->base->value,
                $request->taxPolicy->isZeroRated() ? 'tax:zero-rate' : 'tax:rated',
                'scale:'.$request->roundingPolicy->moneyScale,
                'mode:'.$request->roundingPolicy->moneyMode->value,
                'step-mode:'.$request->roundingPolicy->stepMode->value,
                $request->roundingPolicy->step === null ? 'no-step' : 'step',
                $request->netWeight->isZero() ? 'zero-net' : 'positive-net',
                $request->stoneWeight->isZero() ? 'no-stone' : 'stone',
                'purity:'.$request->purity->code,
            ] as $tag) {
                $seen[$tag] = ($seen[$tag] ?? 0) + 1;
            }
        }

        // the generator must really have exercised every branch (and keep doing so if it is edited)
        $expected = ['no-step', 'step', 'zero-net', 'positive-net', 'no-stone', 'stone', 'tax:zero-rate', 'tax:rated', 'scale:0', 'scale:2', 'scale:3'];
        foreach (WastageType::cases() as $c) {
            $expected[] = 'wastage:'.$c->value;
        }
        foreach (MakingChargeType::cases() as $c) {
            $expected[] = 'making:'.$c->value;
        }
        foreach (DiscountType::cases() as $c) {
            $expected[] = 'discount:'.$c->value;
        }
        foreach (TaxBase::cases() as $c) {
            $expected[] = 'tax:'.$c->value;
        }
        foreach (RoundingMode::cases() as $c) {
            $expected[] = 'mode:'.$c->value;
            $expected[] = 'step-mode:'.$c->value;
        }
        foreach (['22K', '21K', '18K', '916', 'S925'] as $code) {
            $expected[] = 'purity:'.$code;
        }
        foreach ($expected as $tag) {
            $this->assertGreaterThanOrEqual(3, $seen[$tag] ?? 0, "the random requests never (or hardly ever) covered '{$tag}'");
        }
    }

    public function test_the_exact_brief_invariant_subtotal_minus_discount_plus_tax_plus_round_off_equals_grand_total(): void
    {
        mt_srand(7);
        for ($i = 0; $i < 300; $i++) {
            $q = GoldPriceCalculator::quote($this->randomRequest());

            $this->assertTrue(
                $q->subtotal->sub($q->discount)->add($q->tax)->add($q->roundOff)->eq($q->grandTotal),
                "request #{$i}: {$q->subtotal} − {$q->discount} + {$q->tax} + {$q->roundOff} ≠ {$q->grandTotal}",
            );
        }
    }

    // ------------------------------------------------------------------ monotonicity

    public static function termSets(): array
    {
        return [
            'gold only' => [[]],
            'wastage 8%' => [['wastage' => Wastage::percent('8')]],
            'wastage 0.5 g' => [['wastage' => Wastage::grams('0.5')]],
            'making per gram' => [['making' => MakingCharge::perGram('450')]],
            'making per bhori' => [['making' => MakingCharge::perBhori('6000')]],
            'making fixed + stone charge' => [['making' => MakingCharge::fixed('5000'), 'stoneCharge' => '3000']],
            'making 10% of gold' => [['making' => MakingCharge::percentOfGold('10')]],
            'fixed discount + tax on all' => [[
                'making' => MakingCharge::fixed('5000'), 'discount' => Discount::fixed('2000'),
                'tax' => TaxPolicy::exclusive('5', TaxBase::All),
            ]],
            'percent discount + tax on making only' => [[
                'making' => MakingCharge::perGram('450'), 'discount' => Discount::percent('7.5'),
                'tax' => TaxPolicy::exclusive('7.5', TaxBase::MakingOnly),
            ]],
            'percent discount + tax on making and wastage' => [[
                'wastage' => Wastage::percent('8'), 'making' => MakingCharge::perBhori('6000'),
                'discount' => Discount::percent('10'), 'tax' => TaxPolicy::exclusive('10', TaxBase::MakingAndWastage),
            ]],
            'step 10 + percent discount + tax on all' => [[
                'discount' => Discount::percent('3'), 'tax' => TaxPolicy::exclusive('5', TaxBase::All),
                'rounding' => new RoundingPolicy(step: '10'),
            ]],
            'whole taka, half-even, percent discount, tax on making only' => [[
                'making' => MakingCharge::perGram('450'), 'discount' => Discount::percent('5'),
                'tax' => TaxPolicy::exclusive('15', TaxBase::MakingOnly),
                'rounding' => new RoundingPolicy(moneyScale: 0, moneyMode: RoundingMode::HalfEven),
            ]],
            'round-up modes everywhere' => [[
                'wastage' => Wastage::percent('2.75'), 'making' => MakingCharge::percentOfGold('9.5'),
                'discount' => Discount::percent('4.5'), 'tax' => TaxPolicy::exclusive('7.5', TaxBase::MakingAndWastage),
                'rounding' => new RoundingPolicy(moneyMode: RoundingMode::Up, step: '5', stepMode: RoundingMode::Ceiling),
            ]],
        ];
    }

    /**
     * Sweeps a piece from 1 point upward in random steps of 1 to 300 point (about 123 to 37,000 taka of gold per step).
     * At that granularity the price can only rise. It is NOT claimed for steps so small that the subtotal moves by a
     * single paisa — see test_documented_limit_… below.
     */
    #[DataProvider('termSets')]
    public function test_a_heavier_piece_never_costs_less_at_equal_terms(array $terms): void
    {
        mt_srand(11664);
        $points = Decimal::zero();
        $previous = null;

        for ($step = 0; $step < 60; $step++) {
            $points = $points->add(mt_rand(1, 300));
            $current = $this->quote($terms + ['gross' => Weight::fromPoint($points), 'rate' => '118080']);

            if ($previous !== null) {
                $at = "{$points} point";
                $this->assertTrue($current->netWeight->gt($previous->netWeight), $at);
                $this->assertTrue($current->goldValue->gte($previous->goldValue), "gold value at {$at}");
                $this->assertTrue($current->wastageValue->gte($previous->wastageValue), "wastage value at {$at}");
                $this->assertTrue($current->makingCharge->gte($previous->makingCharge), "making at {$at}");
                $this->assertTrue($current->subtotal->gte($previous->subtotal), "subtotal at {$at}");
                $this->assertTrue($current->grandTotal->gte($previous->grandTotal), "grand total at {$at}: {$previous->grandTotal} → {$current->grandTotal}");
                $this->assertTrue($current->fineWeight->grams()->gte($previous->fineWeight->grams()), "fine weight at {$at}");
            }
            $previous = $current;
        }
    }

    /**
     * KNOWN LIMIT, pinned so nobody is surprised by it (and so a change to the discount-spread rule shows up here).
     *
     * Every line is rounded on its own, and the taxable base carries the discount ACTUALLY GRANTED (already rounded).
     * With a PERCENT discount and a tax base other than "all", a tiny weight increase can make the rounded discount
     * jump by one paisa in step with the subtotal; subtotal − discount then stays put while the taxable base, spread
     * over a slightly larger subtotal, shrinks — and the tax drops by a paisa. Not seen at gold-like rates with steps
     * of a point or more (the sweep above), but possible at silver-like rates and steps of 0.00001 g.
     *
     * Rate 1,500 per bhori; making 450 per gram; 5% discount; 10% tax on the making charge only:
     *
     *   0.00431 g   gold    = 0.00431 × 1,500 / 11.664 = 0.55426 → 0.55
     *               making  = 0.00431 × 450 = 1.9395 → 1.94;      subtotal 0.55 + 1.94 = 2.49
     *               discount= 5% of 2.49 = 0.1245 → 0.12;         after discount 2.49 − 0.12 = 2.37
     *               taxable = 1.94 × 2.37 / 2.49 = 1.8465 → 1.85; tax = 0.185 → 0.19 (a tie goes up)
     *               total   = 2.37 + 0.19 = 2.56
     *   0.00432 g   gold    = 0.00432 × 1,500 / 11.664 = 0.55555 → 0.56
     *               making  = 0.00432 × 450 = 1.944 → 1.94;       subtotal 0.56 + 1.94 = 2.50
     *               discount= 5% of 2.50 = 0.125 → 0.13 (a tie);  after discount 2.50 − 0.13 = 2.37   ← unchanged
     *               taxable = 1.94 × 2.37 / 2.50 = 1.8391 → 1.84; tax = 0.184 → 0.18
     *               total   = 2.37 + 0.18 = 2.55
     */
    public function test_documented_limit_a_one_paisa_dip_is_possible_at_micro_weights_with_a_percent_discount_and_a_partial_tax_base(): void
    {
        $terms = [
            'rate' => '1500', 'making' => MakingCharge::perGram('450'),
            'discount' => Discount::percent('5'), 'tax' => TaxPolicy::exclusive('10', TaxBase::MakingOnly),
        ];

        $lighter = $this->quote($terms + ['gross' => '0.00431']);
        $heavier = $this->quote($terms + ['gross' => '0.00432']);

        $this->assertAmounts([
            'gold_value' => '0.55', 'making_charge' => '1.94', 'subtotal' => '2.49', 'discount' => '0.12',
            'taxable_base' => '1.85', 'tax' => '0.19', 'grand_total' => '2.56',
        ], $lighter);
        $this->assertAmounts([
            'gold_value' => '0.56', 'making_charge' => '1.94', 'subtotal' => '2.50', 'discount' => '0.13',
            'taxable_base' => '1.84', 'tax' => '0.18', 'grand_total' => '2.55',
        ], $heavier);
        $this->assertSame('0.01', $lighter->grandTotal->sub($heavier->grandTotal)->toScale(2), 'the dip is exactly one paisa');
    }

    public function test_a_heavier_stone_in_the_same_piece_never_raises_the_price(): void
    {
        // gross 20 g fixed; the stones grow from 0 to 20 g in 1 g steps, so the gold shrinks while the stone charge is a constant
        $previous = null;
        $stone = Decimal::zero();
        while ($stone->lte(20)) {
            $q = $this->quote([
                'gross' => '20', 'stone' => $stone->toString(), 'rate' => '118000', 'stoneCharge' => '4000',
                'wastage' => Wastage::percent('5'), 'making' => MakingCharge::perGram('450'),
                'discount' => Discount::percent('5'), 'tax' => TaxPolicy::exclusive('5', TaxBase::MakingAndWastage),
            ]);

            if ($previous !== null) {
                $this->assertTrue($q->grandTotal->lte($previous->grandTotal), "stone {$stone} g");
                $this->assertTrue($q->netWeight->lt($previous->netWeight));
            }
            $previous = $q;
            $stone = $stone->add(1);
        }
    }

    public function test_the_same_weight_reached_by_different_gross_and_stone_costs_the_same(): void
    {
        $terms = ['rate' => '118000', 'wastage' => Wastage::percent('6'), 'making' => MakingCharge::perGram('450'), 'stoneCharge' => '3250'];

        $a = $this->quote($terms + ['gross' => '25', 'stone' => '1.5']);
        $b = $this->quote($terms + ['gross' => '30', 'stone' => '6.5']);
        $c = $this->quote($terms + ['gross' => '23.5']);

        $this->assertSame($a->toArray()['grand_total'], $b->toArray()['grand_total']);
        $this->assertSame($a->toArray()['grand_total'], $c->toArray()['grand_total']);
    }

    // ------------------------------------------------------------------ the checker

    private function assertInvoiceIsConsistent(PriceRequest $r, PriceBreakdown $q, string $ctx): void
    {
        $p = $r->roundingPolicy;
        $scale = $p->moneyScale;
        $mode = $p->moneyMode;
        $bhori = Decimal::of(Weight::GRAMS_PER_BHORI);
        $one = Decimal::one();
        $hundred = Decimal::of(100);
        $net = $r->netWeight->grams();
        $rate = $r->ratePerBhori;

        // ---- weights
        $this->assertTrue($q->netWeight->grams()->eq($r->grossWeight->grams()->sub($r->stoneWeight->grams())), "{$ctx}: net = gross − stone");
        $this->assertFalse($q->netWeight->isNegative(), "{$ctx}: net weight");
        $this->assertTrue($q->billableWeight->eq($q->netWeight->add($q->wastageWeight)), "{$ctx}: billable = net + wastage");
        match ($r->wastage->type) {
            WastageType::None => $this->assertTrue($q->wastageWeight->isZero(), "{$ctx}: no wastage"),
            WastageType::Percent => $this->assertTrue($q->wastageWeight->grams()->mul(100)->eq($net->mul($r->wastage->value)), "{$ctx}: wastage × 100 = net × percent (exact)"),
            WastageType::Grams => $this->assertTrue($q->wastageWeight->grams()->eq($r->wastage->value), "{$ctx}: fixed wastage"),
        };
        $this->assertLessThanOrEqual(Weight::DB_SCALE, $q->fineWeight->grams()->scale(), "{$ctx}: fine weight scale");
        $this->assertFalse($q->fineWeight->gt($q->netWeight), "{$ctx}: fine weight cannot exceed net");

        // ---- every line is the correctly rounded value of its exact definition
        $this->assertRounded($q->goldValue, $net->mul($rate), $bhori, $scale, $mode, "{$ctx}: gold value");
        $this->assertRounded($q->wastageValue, $q->wastageWeight->grams()->mul($rate), $bhori, $scale, $mode, "{$ctx}: wastage value");
        $making = $r->makingCharge;
        match ($making->type) {
            MakingChargeType::None => $this->assertTrue($q->makingCharge->isZero(), "{$ctx}: no making"),
            MakingChargeType::PerGram => $this->assertRounded($q->makingCharge, $net->mul($making->value), $one, $scale, $mode, "{$ctx}: making per gram"),
            MakingChargeType::PerBhori => $this->assertRounded($q->makingCharge, $net->mul($making->value), $bhori, $scale, $mode, "{$ctx}: making per bhori"),
            MakingChargeType::Fixed => $this->assertRounded($q->makingCharge, $making->value, $one, $scale, $mode, "{$ctx}: fixed making"),
            MakingChargeType::PercentOfGold => $this->assertRounded($q->makingCharge, $q->goldValue->mul($making->value), $hundred, $scale, $mode, "{$ctx}: making % of the printed gold line"),
        };
        $this->assertRounded($q->stoneCharge, $r->stoneCharge, $one, $scale, $mode, "{$ctx}: stone charge");

        // ---- subtotal and discount
        $this->assertTrue($q->subtotal->eq($q->goldValue->add($q->wastageValue)->add($q->makingCharge)->add($q->stoneCharge)), "{$ctx}: subtotal is the sum of the printed lines");
        match ($r->discount->type) {
            DiscountType::None => $this->assertTrue($q->discount->isZero(), "{$ctx}: no discount"),
            DiscountType::Fixed => $this->assertRounded($q->discount, $r->discount->value, $one, $scale, $mode, "{$ctx}: fixed discount"),
            DiscountType::Percent => $this->assertRounded($q->discount, $q->subtotal->mul($r->discount->value), $hundred, $scale, $mode, "{$ctx}: percent discount"),
        };
        $this->assertFalse($q->discount->isNegative(), "{$ctx}: discount sign");
        $this->assertTrue($q->discount->lte($q->subtotal), "{$ctx}: discount ≤ subtotal");
        $afterDiscount = $q->subtotal->sub($q->discount);

        // ---- tax: the discount is spread proportionally, then rounded once
        if ($r->taxPolicy->base === TaxBase::All) {
            $this->assertTrue($q->taxableBase->eq($afterDiscount), "{$ctx}: taxable base (all)");
        } elseif ($q->subtotal->isZero()) {
            $this->assertTrue($q->taxableBase->isZero(), "{$ctx}: taxable base of nothing");
        } else {
            $component = $r->taxPolicy->base === TaxBase::MakingOnly ? $q->makingCharge : $q->makingCharge->add($q->wastageValue);
            $this->assertRounded($q->taxableBase, $component->mul($afterDiscount), $q->subtotal, $scale, $mode, "{$ctx}: taxable base C × (S − D) / S");
        }
        $this->assertFalse($q->taxableBase->isNegative(), "{$ctx}: taxable base sign");
        $this->assertTrue($q->taxableBase->lte($afterDiscount), "{$ctx}: taxable base ≤ subtotal − discount");
        $this->assertRounded($q->tax, $q->taxableBase->mul($r->taxPolicy->ratePercent), $hundred, $scale, $mode, "{$ctx}: tax");
        $this->assertFalse($q->tax->isNegative(), "{$ctx}: tax sign");

        // ---- totals and the final step
        $this->assertTrue($q->totalBeforeRounding->eq($afterDiscount->add($q->tax)), "{$ctx}: total before rounding");
        $this->assertTrue($q->grandTotal->eq($q->totalBeforeRounding->add($q->roundOff)), "{$ctx}: grand total = total + round-off");
        $this->assertTrue($afterDiscount->add($q->tax)->add($q->roundOff)->eq($q->grandTotal), "{$ctx}: subtotal − discount + tax + round-off = grand total");
        $this->assertFalse($q->grandTotal->isNegative(), "{$ctx}: grand total sign");
        if ($p->step === null) {
            $this->assertTrue($q->roundOff->isZero(), "{$ctx}: no step, no round-off");
        } else {
            $multiples = $q->grandTotal->div($p->step, 0, RoundingMode::Down);
            $this->assertTrue($multiples->mul($p->step)->eq($q->grandTotal), "{$ctx}: grand total is a multiple of the step");
            $this->assertRounded($multiples, $q->totalBeforeRounding, $p->step, 0, $p->stepMode, "{$ctx}: final rounding");
        }

        // ---- scales
        foreach ([
            'gold value' => $q->goldValue, 'wastage value' => $q->wastageValue, 'making' => $q->makingCharge, 'stone' => $q->stoneCharge,
            'subtotal' => $q->subtotal, 'discount' => $q->discount, 'taxable base' => $q->taxableBase, 'tax' => $q->tax,
            'total before rounding' => $q->totalBeforeRounding, 'round-off' => $q->roundOff, 'grand total' => $q->grandTotal,
        ] as $name => $amount) {
            $this->assertLessThanOrEqual($scale, $amount->scale(), "{$ctx}: {$name} has more decimals than the money scale");
        }
        $this->assertSame($scale, $q->moneyScale);

        // ---- lines and price per gram
        $sum = Decimal::zero();
        foreach ($q->lines() as $line) {
            if ($line['key'] !== 'subtotal' && $line['key'] !== 'grand_total') {
                $sum = $sum->add($line['amount']);
            }
        }
        $this->assertTrue($sum->eq($q->grandTotal), "{$ctx}: the printed lines add up to the grand total");
        if ($net->isZero()) {
            $this->assertNull($q->effectivePricePerGram, "{$ctx}: price per gram of nothing");
        } else {
            $this->assertRounded($q->effectivePricePerGram, $q->grandTotal, $net, 4, RoundingMode::HalfUp, "{$ctx}: price per gram");
        }

        // ---- JSON-safe
        $array = $q->toArray();
        array_walk_recursive($array, fn ($v) => $this->assertTrue(is_string($v) || is_int($v) || $v === null, "{$ctx}: toArray holds a ".get_debug_type($v)));
        $this->assertSame($array, json_decode(json_encode($array, JSON_THROW_ON_ERROR), true), "{$ctx}: JSON round trip");
    }

    /**
     * Is $rounded the correct rounding, to $scale decimals with $mode, of $numerator / $divisor?
     * Uses exact multiplication only:  error = numerator − rounded × divisor = (exact − rounded) × divisor.
     * (Every exact value in this library is non-negative, so Down = Floor and Up = Ceiling.)
     */
    private function assertRounded(Decimal $rounded, Decimal $numerator, Decimal $divisor, int $scale, RoundingMode $mode, string $what): void
    {
        $this->assertLessThanOrEqual($scale, $rounded->scale(), "{$what}: more decimals than the scale ({$rounded})");

        $unit = Decimal::of($scale === 0 ? '1' : '0.'.str_repeat('0', $scale - 1).'1');
        $error = $numerator->sub($rounded->mul($divisor));
        $oneUnit = $unit->mul($divisor);
        $half = $oneUnit->mul('0.5');
        $message = "{$what}: {$numerator} / {$divisor} was rounded to {$rounded} ({$mode->value}, scale {$scale})";

        switch ($mode) {
            case RoundingMode::Down:
            case RoundingMode::Floor:
                $this->assertTrue($error->gte(0) && $error->lt($oneUnit), $message);
                break;
            case RoundingMode::Up:
            case RoundingMode::Ceiling:
                $this->assertTrue($error->lte(0) && $error->gt($oneUnit->neg()), $message);
                break;
            case RoundingMode::HalfUp:      // a tie (error = −half) went UP
                $this->assertTrue($error->gte($half->neg()) && $error->lt($half), $message);
                break;
            case RoundingMode::HalfDown:    // a tie (error = +half) went DOWN
                $this->assertTrue($error->gt($half->neg()) && $error->lte($half), $message);
                break;
            case RoundingMode::HalfEven:
                $this->assertTrue($error->abs()->lte($half), $message);
                if ($error->abs()->eq($half)) {
                    $lastDigit = substr(str_replace('.', '', $rounded->toScale($scale)), -1);
                    $this->assertContains($lastDigit, ['0', '2', '4', '6', '8'], "{$message}: a tie must go to the even neighbour");
                }
                break;
        }
    }

    // ------------------------------------------------------------------ the random request generator

    /** digits only: a non-negative decimal string with up to $maxIntDigits integer and $maxDecimals fractional digits */
    private function number(int $maxIntDigits, int $maxDecimals, bool $mayBeZero = true): string
    {
        $int = (string) mt_rand($mayBeZero ? 0 : 1, 9);
        for ($more = mt_rand(0, $maxIntDigits - 1); $more > 0; $more--) {
            $int .= (string) mt_rand(0, 9);
        }
        $int = ltrim($int, '0');
        $int = $int === '' ? '0' : $int;

        $fraction = '';
        for ($digits = mt_rand(0, $maxDecimals); $digits > 0; $digits--) {
            $fraction .= (string) mt_rand(0, 9);
        }

        return $fraction === '' ? $int : "{$int}.{$fraction}";
    }

    private function pick(array $items): mixed
    {
        return $items[mt_rand(0, count($items) - 1)];
    }

    private function randomRequest(): PriceRequest
    {
        $gross = mt_rand(1, 14) === 1 ? '0' : $this->number(3, 5);
        // stones: none, or a tenth to all of the gross weight, cut down to 5 decimals so it can never exceed it
        $stone = mt_rand(1, 3) === 1
            ? '0'
            : Decimal::of($gross)->mul(Decimal::of(mt_rand(0, 10))->mul('0.1'))->round(Weight::DB_SCALE, RoundingMode::Down)->toString();

        $wastage = match (mt_rand(0, 2)) {
            0 => Wastage::none(),
            1 => Wastage::percent($this->number(2, 2)),
            2 => Wastage::grams($this->number(1, 5)),
        };
        $making = match (mt_rand(0, 4)) {
            0 => MakingCharge::none(),
            1 => MakingCharge::perGram($this->number(4, 2)),
            2 => MakingCharge::perBhori($this->number(5, 2)),
            3 => MakingCharge::fixed($this->number(5, 3)),
            4 => MakingCharge::percentOfGold($this->number(2, 2)),
        };

        $scale = $this->pick([0, 2, 2, 2, 3]);
        $steps = ['1', '5', '10', '100'];
        if ($scale >= 1) {
            $steps[] = '0.5';
        }
        if ($scale >= 2) {
            $steps[] = '0.05';
        }
        $rounding = new RoundingPolicy(
            moneyScale: $scale,
            moneyMode: $this->pick(RoundingMode::cases()),
            step: mt_rand(0, 1) === 1 ? $this->pick($steps) : null,
            stepMode: $this->pick(RoundingMode::cases()),
        );

        $terms = [
            'gross' => $gross,
            'stone' => $stone,
            'purity' => $this->pick([Purity::karat(22), Purity::karat(21), Purity::karat(18), Purity::custom('916', '0.916'), Purity::silver('0.925')]),
            'rate' => $this->number(6, 2, false),
            'wastage' => $wastage,
            'making' => $making,
            'stoneCharge' => mt_rand(0, 1) === 1 ? '0' : $this->number(5, 3),
            'tax' => mt_rand(1, 4) === 1
                ? TaxPolicy::exclusive('0', $this->pick(TaxBase::cases()))
                : TaxPolicy::exclusive($this->number(2, 2), $this->pick(TaxBase::cases())),
            'rounding' => $rounding,
        ];

        // the discount: none, a percentage (sometimes all of it), or a flat amount that is guaranteed not to exceed the subtotal
        $terms['discount'] = match (mt_rand(0, 2)) {
            0 => Discount::none(),
            1 => Discount::percent(mt_rand(1, 10) === 1 ? '100' : $this->number(2, 2)),
            2 => Discount::fixed(
                GoldPriceCalculator::quote($this->request($terms))->subtotal
                    ->mul(Decimal::of(mt_rand(0, 100))->mul('0.01'))
                    ->round($scale, RoundingMode::Down)
                    ->toString()
            ),
        };

        return $this->request($terms);
    }
}
