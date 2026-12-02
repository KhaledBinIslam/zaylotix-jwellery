<?php

namespace Tests\Unit\Gold;

use App\Support\Gold\Weight;
use App\Support\Math\Decimal;
use App\Support\Math\RoundingMode;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Bangladesh traditional gold units:
 *   1 bhori = 11.664 g = 16 ana;  1 ana = 6 ratti;  1 ratti = 10 point.
 * All expected numbers below are worked out by hand from those definitions.
 */
class WeightTest extends TestCase
{
    public function test_the_unit_constants_are_mutually_consistent(): void
    {
        $bhori = Decimal::of(Weight::GRAMS_PER_BHORI);

        $this->assertSame(Weight::GRAMS_PER_ANA, $bhori->div(Weight::ANA_PER_BHORI, 5)->toString(), '11.664 / 16');
        $this->assertSame(Weight::GRAMS_PER_RATTI, Decimal::of(Weight::GRAMS_PER_ANA)->div(Weight::RATTI_PER_ANA, 5)->toString(), '0.729 / 6');
        $this->assertSame(Weight::GRAMS_PER_POINT, Decimal::of(Weight::GRAMS_PER_RATTI)->div(Weight::POINT_PER_RATTI, 5)->toString(), '0.1215 / 10');
        $this->assertSame(Weight::POINT_PER_BHORI, Weight::ANA_PER_BHORI * Weight::RATTI_PER_ANA * Weight::POINT_PER_RATTI);
        $this->assertTrue(Decimal::of(Weight::GRAMS_PER_POINT)->mul(Weight::POINT_PER_BHORI)->eq(Weight::GRAMS_PER_BHORI));
        // every unit is exact within the persisted 5 decimals
        $this->assertLessThanOrEqual(Weight::DB_SCALE, Decimal::of(Weight::GRAMS_PER_POINT)->scale());
    }

    public function test_conversion_into_grams_is_exact(): void
    {
        $this->assertSame('11.664', Weight::fromBhori(1)->grams()->toString());
        $this->assertSame('29.16', Weight::fromBhori('2.5')->grams()->toString());
        $this->assertSame('0.729', Weight::fromAna(1)->grams()->toString());
        $this->assertSame('11.664', Weight::fromAna(16)->grams()->toString());
        $this->assertSame('0.729', Weight::fromRatti(6)->grams()->toString());
        $this->assertSame('0.1215', Weight::fromRatti(1)->grams()->toString());
        $this->assertSame('0.1215', Weight::fromPoint(10)->grams()->toString());
        $this->assertSame('0.01215', Weight::fromPoint(1)->grams()->toString());
        $this->assertSame('11.664', Weight::fromPoint(960)->grams()->toString());
        $this->assertSame('1.5', Weight::fromMilligrams(1500)->grams()->toString());
        $this->assertSame('5.123', Weight::fromGrams('5.123')->grams()->toString());
        $this->assertSame('1500', Weight::fromGrams('1.5')->milligrams()->toString());
    }

    public function test_a_mixed_traditional_weight(): void
    {
        // 2 bhori 3 ana 4 ratti 5 point = 23.328 + 2.187 + 0.486 + 0.06075 g
        $w = Weight::fromBhoriAnaRattiPoint(2, 3, 4, 5);

        $this->assertSame('26.06175', $w->grams()->toString());
        $this->assertSame('26.06175', $w->toDatabase());

        $b = $w->breakdown();
        $this->assertSame([2, 3, 4, '5'], [$b['bhori'], $b['ana'], $b['ratti'], $b['point']->toString()]);
        $this->assertFalse($b['negative']);
        $this->assertSame('2 bhori 3 ana 4 ratti 5 point', $w->format('en'));
        $this->assertSame('2 ভরি 3 আনা 4 রতি 5 পয়েন্ট', $w->format('bn'));
    }

    public function test_the_customer_gold_example_from_the_brief(): void
    {
        // Customer receives 2 bhori, returns 1 bhori → exactly 1 bhori still due.
        $remaining = Weight::fromBhori(2)->sub(Weight::fromBhori(1));

        $this->assertTrue($remaining->eq(Weight::fromBhori(1)));
        $this->assertSame('11.664', $remaining->grams()->toString());
        $this->assertSame('1 bhori', $remaining->format('en'));
        $this->assertSame('1', $remaining->bhori(4)->toString());
    }

    public function test_grams_to_traditional_units_for_display(): void
    {
        // 5.123 g → 421.65 points (5.123 / 0.01215 = 421.646…) = 0 bhori, 7 ana (420 pt), 0 ratti, 1.65 point
        $b = Weight::fromGrams('5.123')->breakdown(2);
        $this->assertSame([0, 7, 0, '1.65'], [$b['bhori'], $b['ana'], $b['ratti'], $b['point']->toString()]);
        $this->assertSame('7 ana 1.65 point', Weight::fromGrams('5.123')->format('en'));

        // half a bhori
        $this->assertSame('0.5', Weight::fromGrams('5.832')->bhori(4)->toString());
        $this->assertSame('8 ana', Weight::fromGrams('5.832')->format('en'));
        // 1 g in bhori, 4 places: 0.0857
        $this->assertSame('0.0857', Weight::fromGrams(1)->bhori(4)->toString());
        $this->assertSame('82.3', Weight::fromGrams(1)->points(1)->toString(), '1 / 0.01215 = 82.30452… points');
    }

    public function test_rounding_carries_into_the_next_unit_instead_of_printing_ten_points(): void
    {
        // 9.996 points rounds to 10.00 → must become 1 ratti 0 point
        $b = Weight::fromGrams('0.1214514')->breakdown(2);
        $this->assertSame([0, 0, 1, '0'], [$b['bhori'], $b['ana'], $b['ratti'], $b['point']->toString()]);

        // 59.996 points → 1 ana
        $b = Weight::fromGrams('0.7289514')->breakdown(2);
        $this->assertSame([0, 1, 0, '0'], [$b['bhori'], $b['ana'], $b['ratti'], $b['point']->toString()]);

        // 959.996 points → 1 bhori
        $b = Weight::fromGrams('11.6639514')->breakdown(2);
        $this->assertSame([1, 0, 0, '0'], [$b['bhori'], $b['ana'], $b['ratti'], $b['point']->toString()]);
        $this->assertSame('1 bhori', Weight::fromGrams('11.6639514')->format('en'));
    }

    public function test_zero_and_negative_weights(): void
    {
        $this->assertSame('0 point', Weight::zero()->format('en'));
        $this->assertSame('0 পয়েন্ট', Weight::zero()->format('bn'));
        $this->assertTrue(Weight::zero()->isZero());

        $deficit = Weight::fromBhori(1)->sub(Weight::fromBhori(2));
        $this->assertTrue($deficit->isNegative());
        $this->assertSame('-11.664', $deficit->grams()->toString());
        $this->assertSame('-1 bhori', $deficit->format('en'));
        $this->assertTrue($deficit->breakdown()['negative']);

        $this->assertSame('11.664', $deficit->abs()->grams()->toString());
        $this->assertSame('11.664', $deficit->neg()->grams()->toString());
    }

    public function test_components_cannot_be_negative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Weight::fromBhoriAnaRattiPoint(1, -1);
    }

    public function test_floats_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Weight::fromGrams(11.664);
    }

    public function test_database_representation_rounds_once_at_the_boundary(): void
    {
        $this->assertSame('11.66400', Weight::fromBhori(1)->toDatabase());
        $this->assertSame('10.12346', Weight::fromGrams('10.123456')->toDatabase());
        $this->assertSame('10.12345', Weight::fromGrams('10.123456')->toDatabase(RoundingMode::Down));
        // fine weight of 10 g at a purity with a long fraction: 10 × 0.9166666666 = 9.166666666 → 9.16667
        $this->assertSame('9.16667', Weight::fromGrams(10)->mul('0.9166666666')->toDatabase());
        $this->assertSame('0.00000', Weight::zero()->toDatabase());
    }

    public function test_arithmetic_is_exact_and_immutable(): void
    {
        $a = Weight::fromGrams('0.1');
        $b = Weight::fromGrams('0.2');
        $this->assertSame('0.3', $a->add($b)->grams()->toString());
        $this->assertSame('0.1', $a->grams()->toString());
        $this->assertSame(-1, $a->cmp($b));
        $this->assertTrue($a->lt($b) && $b->gt($a) && $a->eq(Weight::fromMilligrams(100)));
    }

    public function test_round_trip_of_random_traditional_weights(): void
    {
        mt_srand(11664);
        for ($i = 0; $i < 600; $i++) {
            $bhori = mt_rand(0, 200);
            $ana = mt_rand(0, 15);
            $ratti = mt_rand(0, 5);
            $point = mt_rand(0, 9).'.'.mt_rand(0, 99);

            $w = Weight::fromBhoriAnaRattiPoint($bhori, $ana, $ratti, $point);
            $b = $w->breakdown(2);

            $this->assertSame(
                [$bhori, $ana, $ratti, Decimal::of($point)->toString()],
                [$b['bhori'], $b['ana'], $b['ratti'], $b['point']->toString()],
                "round trip failed for {$bhori}/{$ana}/{$ratti}/{$point} = {$w->grams()} g"
            );
        }
    }

    public function test_whole_points_are_exact_in_the_database_but_fractional_points_round_once(): void
    {
        mt_srand(5);
        for ($i = 0; $i < 400; $i++) {
            $w = Weight::fromBhoriAnaRattiPoint(mt_rand(0, 300), mt_rand(0, 15), mt_rand(0, 5), mt_rand(0, 9));
            $this->assertLessThanOrEqual(Weight::DB_SCALE, $w->grams()->scale(), "whole points must fit DECIMAL(16,5): {$w->grams()}");
            $this->assertTrue(Decimal::of($w->toDatabase())->eq($w->grams()), "DB scale lost precision for {$w->grams()}");
        }

        // 0.5 point = 0.006075 g → needs 6 decimals; exact tie at the 5th → HalfUp goes away from zero
        $half = Weight::fromPoint('0.5');
        $this->assertSame('0.006075', $half->grams()->toString());
        $this->assertSame('0.00608', $half->toDatabase());
        $this->assertSame('0.00607', $half->toDatabase(RoundingMode::Down));
    }

    public function test_adding_traditional_weights_matches_adding_their_grams(): void
    {
        mt_srand(99);
        for ($i = 0; $i < 300; $i++) {
            $x = Weight::fromBhoriAnaRattiPoint(mt_rand(0, 50), mt_rand(0, 15), mt_rand(0, 5), mt_rand(0, 9));
            $y = Weight::fromBhoriAnaRattiPoint(mt_rand(0, 50), mt_rand(0, 15), mt_rand(0, 5), mt_rand(0, 9));

            $sumPoints = $x->points(5)->add($y->points(5));
            $this->assertTrue($x->add($y)->points(5)->eq($sumPoints), 'points are additive');
            $this->assertTrue($x->add($y)->sub($y)->eq($x));
        }
    }
}
