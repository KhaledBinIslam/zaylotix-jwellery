<?php

namespace Tests\Unit\Gold\Pricing;

use App\Support\Gold\Purity;
use App\Support\Gold\Weight;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Purity: karat → fineness, validation, and fine weight (net × fineness, 5 decimals, half-up).
 * Expected numbers are worked out by hand; the arithmetic is above each fixture.
 */
class PurityTest extends TestCase
{
    // ------------------------------------------------------------------ karat → fineness

    public static function karatToFineness(): array
    {
        return [
            // 24/24
            '24K is pure' => [24, '1'],
            // 22/24 = 0.916666…  → scale 10, the 11th digit is 6 → rounds UP to …667
            '22K' => [22, '0.9166666667'],
            // 21/24 = 7/8
            '21K' => [21, '0.875'],
            // 18/24 = 3/4
            '18K' => [18, '0.75'],
            // 16/24 = 2/3 = 0.666666… → …667
            '16K' => [16, '0.6666666667'],
            // 14/24 = 7/12 = 0.58333… → 11th digit is 3 → stays …333
            '14K' => [14, '0.5833333333'],
            '12K' => [12, '0.5'],
            // 10/24 = 5/12 = 0.41666… → …667
            '10K' => [10, '0.4166666667'],
            // 9/24 = 3/8
            '9K' => [9, '0.375'],
            // 21.5/24 = 43/48 = 0.8958333… → …333
            'fractional 21.5K' => ['21.5', '0.8958333333'],
            // 1/24 = 0.041666… → 0.0416666667
            '1K' => [1, '0.0416666667'],
            // 20/24 = 5/6 = 0.8333… ; 23/24 = 0.958333…
            '20K' => [20, '0.8333333333'],
            '23K' => [23, '0.9583333333'],
        ];
    }

    #[DataProvider('karatToFineness')]
    public function test_karat_fineness_is_karat_over_24_at_scale_10_half_up(int|string $karat, string $expected): void
    {
        $this->assertSame($expected, Purity::karat($karat)->fineness->toString());
    }

    public function test_karat_identity(): void
    {
        $p = Purity::karat(22);

        $this->assertSame('22K', $p->code);
        $this->assertSame('22K', $p->label);
        $this->assertSame('gold', $p->metal);
        $this->assertSame('22', $p->karat->toString());
        $this->assertTrue($p->isGold());
        $this->assertFalse($p->isSilver());
        $this->assertSame('22K', (string) $p);
    }

    public function test_karat_code_is_normalised_and_the_label_can_be_overridden(): void
    {
        $this->assertSame('22K', Purity::karat('22.0')->code);
        $this->assertSame('21.5K', Purity::karat('21.50')->code);
        $this->assertSame('২২ ক্যারেট', Purity::karat(22, '২২ ক্যারেট')->label);
        $this->assertSame('22K', Purity::karat(22, '২২ ক্যারেট')->code, 'the code stays machine-readable');
    }

    public static function invalidKarats(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            'above 24' => [25],
            'just above 24' => ['24.0001'],
            'not a number' => ['abc'],
            'blank' => [''],
            // 0.0000000001 / 24 = 4.2e-12 rounds to 0.0000000000 at scale 10 → not a valid fineness
            'so small its fineness rounds to zero' => ['0.0000000001'],
        ];
    }

    #[DataProvider('invalidKarats')]
    public function test_invalid_karats_are_rejected(int|string $karat): void
    {
        $this->expectException(InvalidArgumentException::class);
        Purity::karat($karat);
    }

    public function test_the_smallest_karat_whose_fineness_survives_rounding_is_accepted(): void
    {
        // 0.000000003 / 24 = 1.25e-10 → 0.0000000001 at scale 10
        $this->assertSame('0.0000000001', Purity::karat('0.000000003')->fineness->toString());
    }

    // ------------------------------------------------------------------ custom (tenant-defined) grades

    public function test_a_tenant_defined_grade(): void
    {
        // an illustrative value: each shop defines its own "Traditional / সনাতন"
        $p = Purity::custom('TRAD', '0.75', 'সনাতন');

        $this->assertSame('TRAD', $p->code);
        $this->assertSame('সনাতন', $p->label);
        $this->assertSame('gold', $p->metal);
        $this->assertNull($p->karat);
        $this->assertSame('0.75', $p->fineness->toString());
    }

    public function test_a_hallmark_variant_keeps_its_own_fineness(): void
    {
        // a hallmark "916" is 0.916, not 22/24 = 0.91666…
        $hallmark = Purity::custom('22K-916', '0.916');

        $this->assertSame('0.916', $hallmark->fineness->toString());
        $this->assertSame('22K-916', $hallmark->label, 'label defaults to the code');
        $this->assertTrue($hallmark->fineness->lt(Purity::karat(22)->fineness));
    }

    public function test_custom_code_and_label_are_trimmed(): void
    {
        $p = Purity::custom('  TRAD  ', '0.75', '  Old stock ');

        $this->assertSame('TRAD', $p->code);
        $this->assertSame('Old stock', $p->label);
    }

    public function test_fineness_of_exactly_one_and_of_a_tiny_fraction_are_valid(): void
    {
        $this->assertSame('1', Purity::custom('FINE', '1')->fineness->toString());
        $this->assertSame('1', Purity::custom('FINE', 1)->fineness->toString());
        $this->assertSame('0.0000001', Purity::custom('TINY', '0.0000001')->fineness->toString());
    }

    public static function invalidFineness(): array
    {
        return [
            'zero' => ['0'],
            'negative' => ['-0.5'],
            'just above one' => ['1.0001'],
            'two' => [2],
            // a karat passed where a fraction is expected is an error, never silently "22 = 2200 %"
            'a karat passed as fineness' => [22],
            'not a number' => ['abc'],
            'blank' => [''],
        ];
    }

    #[DataProvider('invalidFineness')]
    public function test_fineness_outside_zero_exclusive_to_one_inclusive_is_rejected(int|string $fineness): void
    {
        $this->expectException(InvalidArgumentException::class);
        Purity::custom('X', $fineness);
    }

    public function test_invalid_identity_is_rejected(): void
    {
        foreach ([
            'blank code' => fn () => Purity::custom('', '0.9'),
            'whitespace code' => fn () => Purity::custom('   ', '0.9'),
            'code longer than 40' => fn () => Purity::custom(str_repeat('x', 41), '0.9'),
            'blank label' => fn () => Purity::custom('X', '0.9', '   '),
            'unknown metal' => fn () => Purity::custom('X', '0.9', null, 'platinum'),
            'metal is case-sensitive' => fn () => Purity::custom('X', '0.9', null, 'Gold'),
        ] as $case => $make) {
            try {
                $make();
                $this->fail("expected rejection: {$case}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_code_of_exactly_40_characters_is_accepted(): void
    {
        $this->assertSame(40, mb_strlen(Purity::custom(str_repeat('ক', 40), '0.9')->code), 'length is counted in characters, not bytes');
    }

    public function test_floats_are_rejected_everywhere(): void
    {
        foreach ([
            'karat' => fn () => Purity::karat(22.0),
            'fineness' => fn () => Purity::custom('X', 0.916),
            'silver fineness' => fn () => Purity::silver(0.925),
        ] as $case => $make) {
            try {
                $make();
                $this->fail("a float was accepted: {$case}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ------------------------------------------------------------------ silver

    public function test_silver_defaults(): void
    {
        $p = Purity::silver('0.925');

        // 0.925 × 1000 = 925 per mille
        $this->assertSame('S925', $p->code);
        $this->assertSame('Silver 925', $p->label);
        $this->assertSame('silver', $p->metal);
        $this->assertNull($p->karat);
        $this->assertSame('0.925', $p->fineness->toString());
        $this->assertTrue($p->isSilver());
        $this->assertFalse($p->isGold());
    }

    public function test_silver_per_mille_naming_and_overrides(): void
    {
        // 0.9995 × 1000 = 999.5
        $this->assertSame('S999.5', Purity::silver('0.9995')->code);
        $this->assertSame('S800', Purity::silver('0.800')->code);

        $custom = Purity::silver('0.8', 'SIL-80', 'রুপা ৮০%');
        $this->assertSame('SIL-80', $custom->code);
        $this->assertSame('রুপা ৮০%', $custom->label);
        $this->assertSame('silver', $custom->metal);
    }

    public function test_silver_fineness_is_validated(): void
    {
        foreach (['0', '-0.1', '1.5', 'abc'] as $bad) {
            try {
                Purity::silver($bad);
                $this->fail("silver fineness {$bad} should be rejected");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_custom_grade_can_be_silver(): void
    {
        $p = Purity::custom('STERLING', '0.925', 'Sterling', Purity::SILVER);

        $this->assertTrue($p->isSilver());
        $this->assertSame('Sterling', $p->label);
    }

    // ------------------------------------------------------------------ fine weight

    public static function fineWeights(): array
    {
        $k22 = Purity::karat(22);

        return [
            // 10 × 0.9166666667 = 9.166666667 → 5 decimals: 9.16667
            '10 g of 22K' => [$k22, '10', '9.16667'],
            // 10 × 0.875
            '10 g of 21K' => [Purity::karat(21), '10', '8.75'],
            // 10 × 0.75
            '10 g of 18K' => [Purity::karat(18), '10', '7.5'],
            '10 g of 24K' => [Purity::karat(24), '10', '10'],
            // 10 × 0.916
            '10 g of a 0.916 hallmark' => [Purity::custom('916', '0.916'), '10', '9.16'],
            // one bhori of 22K: 11.664 × 0.9166666667 = 10.6920000003888 → 10.692 (exactly 11.664 × 11/12 = 10.692)
            '1 bhori of 22K' => [$k22, '11.664', '10.692'],
            // 11.664 × 0.875 = 10.206
            '1 bhori of 21K' => [Purity::karat(21), '11.664', '10.206'],
            // 0.5 × 0.9166666667 = 0.45833333335 → the 6th decimal is 3 → down → 0.45833
            '0.5 g of 22K rounds down at the 5th decimal' => [$k22, '0.5', '0.45833'],
            // 1.23456 × 0.875 = 1.08024 exactly (1.23456 × 7 = 8.64192; / 8 = 1.08024)
            '1.23456 g of 21K is exact' => [Purity::karat(21), '1.23456', '1.08024'],
            // 13.4865 × 0.9166666667 = 12.3626250004 → 6th decimal 5 followed by more → up → 12.36263
            '1,110 point of 22K' => [$k22, '13.4865', '12.36263'],
            // 23.5 × 0.9166666667 = 21.54166666745 → 6th decimal is 6 → up → 21.54167
            '23.5 g of 22K' => [$k22, '23.5', '21.54167'],
            // 500 × 0.9166666667 = 458.33333335 → 6th decimal 3 → down → 458.33333
            '500 g of 22K' => [$k22, '500', '458.33333'],
            // exact tie at the 5th decimal: 0.00003 × 0.5 = 0.000015 → half-up goes AWAY from zero → 0.00002
            'a tie goes up' => [Purity::custom('HALF', '0.5'), '0.00003', '0.00002'],
            'another tie goes up' => [Purity::custom('HALF', '0.5'), '0.00001', '0.00001'],
            // 0.00001 × 0.4 = 0.000004 → below the midpoint → 0
            'below the midpoint goes to zero' => [Purity::custom('FOUR', '0.4'), '0.00001', '0'],
            // 100 × 0.925
            '100 g of sterling silver' => [Purity::silver('0.925'), '100', '92.5'],
            'zero weight' => [$k22, '0', '0'],
        ];
    }

    #[DataProvider('fineWeights')]
    public function test_fine_weight_is_net_times_fineness_rounded_half_up_to_5_decimals(Purity $purity, string $netGrams, string $expectedGrams): void
    {
        $fine = $purity->fineWeight(Weight::fromGrams($netGrams));

        $this->assertSame($expectedGrams, $fine->grams()->toString());
        $this->assertLessThanOrEqual(Weight::DB_SCALE, $fine->grams()->scale());
    }

    public function test_fine_weight_of_a_traditional_weight(): void
    {
        // 1 bhori = 11.664 g; 22K → 10.692 g of pure gold
        $this->assertSame('10.692', Purity::karat(22)->fineWeight(Weight::fromBhori(1))->grams()->toString());
        // 2 bhori of 21K = 23.328 × 0.875 = 20.412
        $this->assertSame('20.412', Purity::karat(21)->fineWeight(Weight::fromBhori(2))->grams()->toString());
    }

    public function test_fine_weight_is_never_more_than_the_net_weight(): void
    {
        $net = Weight::fromGrams('12.34567');
        foreach ([Purity::karat(24), Purity::karat(22), Purity::karat(18), Purity::custom('X', '0.5'), Purity::silver('0.925')] as $p) {
            $this->assertFalse($p->fineWeight($net)->gt($net), $p->code);
        }
    }

    // ------------------------------------------------------------------ serialisation

    public function test_array_and_json_forms(): void
    {
        $this->assertSame(
            ['code' => '22K', 'label' => '22K', 'metal' => 'gold', 'karat' => '22', 'fineness' => '0.9166666667'],
            Purity::karat(22)->toArray(),
        );
        $this->assertSame(
            ['code' => 'TRAD', 'label' => 'সনাতন', 'metal' => 'gold', 'karat' => null, 'fineness' => '0.75'],
            Purity::custom('TRAD', '0.75', 'সনাতন')->toArray(),
        );
        $this->assertSame(
            '{"code":"S925","label":"Silver 925","metal":"silver","karat":null,"fineness":"0.925"}',
            json_encode(Purity::silver('0.925')),
        );
    }

    public function test_a_purity_is_immutable(): void
    {
        $p = Purity::karat(22);

        $this->expectException(\Error::class);
        $p->code = '18K';
    }
}
