<?php

namespace Tests\Unit\Math;

use App\Support\Math\Decimal;
use App\Support\Math\RoundingMode;
use DivisionByZeroError;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DecimalTest extends TestCase
{
    // ------------------------------------------------------------------ construction & normalisation

    public static function normalisation(): array
    {
        return [
            'trailing zeros' => ['1.50', '1.5'],
            'negative zero' => ['-0.00', '0'],
            'leading zeros' => ['007', '7'],
            'plus sign' => ['+3.10', '3.1'],
            'all-zero fraction' => ['0.000', '0'],
            'integer zeros are NOT stripped' => ['100', '100'],
            'fraction zero in the middle kept' => ['10.05', '10.05'],
            'negative' => ['-12.340', '-12.34'],
            'padded whitespace' => ['  2.5 ', '2.5'],
        ];
    }

    #[DataProvider('normalisation')]
    public function test_values_are_normalised(string $input, string $expected): void
    {
        $this->assertSame($expected, Decimal::of($input)->toString());
    }

    public function test_integers_are_accepted(): void
    {
        $this->assertSame('42', Decimal::of(42)->toString());
        $this->assertSame('-7', Decimal::of(-7)->toString());
        $this->assertSame('0', Decimal::of(0)->toString());
    }

    public static function invalid(): array
    {
        return [
            'empty' => [''], 'blank' => ['   '], 'letters' => ['abc'], 'exponent' => ['1e5'],
            'thousands separator' => ['1,000'], 'leading dot' => ['.5'], 'trailing dot' => ['5.'],
            'double sign' => ['--1'], 'two dots' => ['1.2.3'], 'unicode digits' => ['১২৩'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_malformed_input_is_rejected(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        Decimal::of($input);
    }

    public function test_floats_and_other_types_are_rejected_on_purpose(): void
    {
        foreach ([11.664, 0.1, 1.0, null, true, [], new \stdClass] as $bad) {
            try {
                Decimal::of($bad);
                $this->fail('Expected rejection of '.get_debug_type($bad));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ------------------------------------------------------------------ exact arithmetic

    public function test_the_classic_float_problem_does_not_exist_here(): void
    {
        $this->assertSame('0.3', Decimal::of('0.1')->add('0.2')->toString());
        $this->assertTrue(Decimal::of('0.1')->add('0.2')->eq('0.3'));
    }

    public function test_add_sub_mul_are_exact(): void
    {
        $this->assertSame('0.2', Decimal::of('0.3')->sub('0.1')->toString());
        $this->assertSame('1.21', Decimal::of('1.1')->mul('1.1')->toString());
        $this->assertSame('34.992', Decimal::of('11.664')->mul(3)->toString());
        $this->assertSame('0', Decimal::of('-1.5')->add('1.5')->toString(), 'must never print -0');
        $this->assertSame('0', Decimal::zero()->neg()->toString());
        $this->assertSame('-0.025', Decimal::of('0.025')->neg()->toString());
        $this->assertSame('0.025', Decimal::of('-0.025')->abs()->toString());
    }

    public function test_arithmetic_beyond_float_precision(): void
    {
        $big = Decimal::of('123456789012345678901234567890.123');
        $this->assertSame('123456789012345678901234567891', $big->add('0.877')->toString());
        $this->assertSame('0.123', $big->sub('123456789012345678901234567890')->toString());
        $this->assertSame('1.000000000000000000000000000001', Decimal::of('1.000000000000000000000000000001')->toString());
    }

    public function test_operations_do_not_mutate_the_receiver(): void
    {
        $a = Decimal::of('5');
        $a->add(1)->mul(3)->neg();
        $this->assertSame('5', $a->toString());
    }

    // ------------------------------------------------------------------ division

    public function test_division_by_zero_throws(): void
    {
        $this->expectException(DivisionByZeroError::class);
        Decimal::of(1)->div(0, 2);
    }

    public function test_repeating_and_exact_quotients(): void
    {
        $this->assertSame('0.33', Decimal::of(1)->div(3, 2)->toString());
        $this->assertSame('0.67', Decimal::of(2)->div(3, 2)->toString());
        $this->assertSame('3.14286', Decimal::of(22)->div(7, 5)->toString());
        $this->assertSame('0.125', Decimal::of(1)->div(8, 3)->toString());
        // 1 / 11.664 = 0.0857338820301783…  → 0.085734 at 6 places (…33|88 rounds up)
        $this->assertSame('0.085734', Decimal::of(1)->div('11.664', 6)->toString());
        $this->assertSame('0.085733', Decimal::of(1)->div('11.664', 6, RoundingMode::Down)->toString());
    }

    /**
     * 10 / 4 = 2.5 (an exact tie at scale 0), and its negative.
     * Expected values are worked out by hand from the definition of each mode.
     */
    public static function tieAtZeroScale(): array
    {
        return [
            //                   mode                      +2.5  -2.5
            'half up' => [RoundingMode::HalfUp, '3', '-3'],
            'half even' => [RoundingMode::HalfEven, '2', '-2'],
            'half down' => [RoundingMode::HalfDown, '2', '-2'],
            'down (toward zero)' => [RoundingMode::Down, '2', '-2'],
            'up (away from zero)' => [RoundingMode::Up, '3', '-3'],
            'floor' => [RoundingMode::Floor, '2', '-3'],
            'ceiling' => [RoundingMode::Ceiling, '3', '-2'],
        ];
    }

    #[DataProvider('tieAtZeroScale')]
    public function test_every_rounding_mode_on_an_exact_tie_via_division(RoundingMode $mode, string $positive, string $negative): void
    {
        $this->assertSame($positive, Decimal::of(10)->div(4, 0, $mode)->toString(), "10/4 {$mode->value}");
        $this->assertSame($negative, Decimal::of(-10)->div(4, 0, $mode)->toString(), "-10/4 {$mode->value}");
        $this->assertSame($negative, Decimal::of(10)->div(-4, 0, $mode)->toString(), "10/-4 {$mode->value}");
        $this->assertSame($positive, Decimal::of(-10)->div(-4, 0, $mode)->toString(), "-10/-4 {$mode->value}");
    }

    #[DataProvider('tieAtZeroScale')]
    public function test_every_rounding_mode_on_an_exact_tie_via_round(RoundingMode $mode, string $positive, string $negative): void
    {
        $this->assertSame($positive, Decimal::of('2.5')->round(0, $mode)->toString());
        $this->assertSame($negative, Decimal::of('-2.5')->round(0, $mode)->toString());
    }

    public function test_half_even_alternates_correctly_around_ties(): void
    {
        foreach ([['0.5', '0'], ['1.5', '2'], ['2.5', '2'], ['3.5', '4'], ['4.5', '4'], ['-0.5', '0'], ['-1.5', '-2'], ['-2.5', '-2'], ['-3.5', '-4']] as [$in, $out]) {
            $this->assertSame($out, Decimal::of($in)->round(0, RoundingMode::HalfEven)->toString(), "half-even {$in}");
        }
    }

    /**
     * Regression: parity must come from the digit AT the rounding position.
     * 1.305 truncates to 1.30, whose normalised string "1.3" ends in 3 (odd) —
     * but the digit at the 2nd decimal is 0 (even), so half-even keeps 1.30.
     */
    public function test_half_even_uses_the_digit_at_the_rounding_position_not_the_normalised_string(): void
    {
        $this->assertSame('1.3', Decimal::of('1.305')->round(2, RoundingMode::HalfEven)->toString(), '1.305 → 1.30 (previous digit 0 is even)');
        $this->assertSame('1.32', Decimal::of('1.315')->round(2, RoundingMode::HalfEven)->toString(), '1.315 → 1.32 (previous digit 1 is odd)');
        $this->assertSame('1.32', Decimal::of('1.325')->round(2, RoundingMode::HalfEven)->toString(), '1.325 → 1.32 (previous digit 2 is even)');
        $this->assertSame('1.34', Decimal::of('1.335')->round(2, RoundingMode::HalfEven)->toString(), '1.335 → 1.34 (previous digit 3 is odd)');
        $this->assertSame('20', Decimal::of('20.5')->round(0, RoundingMode::HalfEven)->toString(), '20.5 → 20');
        $this->assertSame('0.12', Decimal::of(1)->div(8, 2, RoundingMode::HalfEven)->toString(), '0.125 → 0.12');
        $this->assertSame('0.13', Decimal::of(1)->div(8, 2, RoundingMode::HalfUp)->toString(), '0.125 → 0.13');
    }

    public function test_half_up_and_down_around_the_midpoint(): void
    {
        $this->assertSame('1.23', Decimal::of('1.2349')->round(2)->toString());
        $this->assertSame('1.24', Decimal::of('1.2350')->round(2)->toString());
        $this->assertSame('1.24', Decimal::of('1.2351')->round(2)->toString());
        $this->assertSame('-1.24', Decimal::of('-1.235')->round(2, RoundingMode::HalfUp)->toString());
        $this->assertSame('-1.23', Decimal::of('-1.235')->round(2, RoundingMode::HalfDown)->toString());
        $this->assertSame('-1.24', Decimal::of('-1.2351')->round(2, RoundingMode::HalfDown)->toString());
    }

    public function test_directed_rounding_of_tiny_values(): void
    {
        $this->assertSame('0', Decimal::of('0.004')->round(2, RoundingMode::HalfUp)->toString());
        $this->assertSame('0.01', Decimal::of('0.004')->round(2, RoundingMode::Up)->toString());
        $this->assertSame('0.01', Decimal::of('0.004')->round(2, RoundingMode::Ceiling)->toString());
        $this->assertSame('0', Decimal::of('0.004')->round(2, RoundingMode::Floor)->toString());
        $this->assertSame('-0.01', Decimal::of('-0.004')->round(2, RoundingMode::Floor)->toString());
        $this->assertSame('0', Decimal::of('-0.004')->round(2, RoundingMode::Ceiling)->toString(), 'ceiling(-0.004) is 0, never "-0"');
        $this->assertSame('0', Decimal::of('-0.004')->round(2, RoundingMode::Down)->toString());
        $this->assertSame('-0.01', Decimal::of('-0.004')->round(2, RoundingMode::Up)->toString());
    }

    public function test_round_never_adds_digits(): void
    {
        $this->assertSame('1.5', Decimal::of('1.5')->round(4)->toString());
        $this->assertSame('7', Decimal::of('7')->round(2)->toString());
    }

    public function test_round_to_multiple(): void
    {
        $this->assertSame('1230', Decimal::of(1234)->roundToMultiple(10)->toString());
        $this->assertSame('1240', Decimal::of(1235)->roundToMultiple(10)->toString(), 'tie goes away from zero');
        $this->assertSame('1240', Decimal::of(1235)->roundToMultiple(10, RoundingMode::HalfEven)->toString(), '123.5 → 124 (123 is odd)');
        $this->assertSame('1220', Decimal::of(1225)->roundToMultiple(10, RoundingMode::HalfEven)->toString(), '122.5 → 122 (122 is even)');
        $this->assertSame('1.5', Decimal::of('1.26')->roundToMultiple('0.5')->toString());
        $this->assertSame('1', Decimal::of('1.24')->roundToMultiple('0.5')->toString());
        $this->expectException(InvalidArgumentException::class);
        Decimal::of(5)->roundToMultiple(0);
    }

    public function test_percent(): void
    {
        $this->assertSame('450', Decimal::of('15000.00')->percent(3, 2)->toString());
        $this->assertSame('260', Decimal::of('1999.99')->percent(13, 2)->toString(), '259.9987 → 260.00');
        $this->assertSame('0.87', Decimal::of('11.664')->percent('7.5', 2)->toString(), '11.664 × 7.5% = 0.8748 → 0.87');
        $this->assertSame('0.88', Decimal::of('11.664')->percent('7.5', 2, RoundingMode::Up)->toString());
    }

    // ------------------------------------------------------------------ comparison

    public function test_comparison(): void
    {
        $this->assertSame(0, Decimal::of('1.0')->cmp('1'));
        $this->assertTrue(Decimal::of('1.0')->eq(1));
        $this->assertTrue(Decimal::of('0.999')->lt(1));
        $this->assertTrue(Decimal::of('1.001')->gt(1));
        $this->assertTrue(Decimal::of(1)->lte(1) && Decimal::of(1)->gte(1));
        $this->assertSame('2', Decimal::of(2)->max('1.5')->toString());
        $this->assertSame('1.5', Decimal::of(2)->min('1.5')->toString());
        $this->assertSame(-1, Decimal::of('-0.001')->sign());
        $this->assertSame(0, Decimal::of('-0.000')->sign());
        $this->assertSame(1, Decimal::of('0.001')->sign());
        $this->assertTrue(Decimal::of('-0.0')->isZero());
    }

    // ------------------------------------------------------------------ output

    public function test_to_scale_pads_and_rounds(): void
    {
        $this->assertSame('1250.50', Decimal::of('1250.5')->toScale(2));
        $this->assertSame('3', Decimal::of('2.5')->toScale(0));
        $this->assertSame('2', Decimal::of('2.5')->toScale(0, RoundingMode::HalfEven));
        $this->assertSame('0.00', Decimal::of('-0.004')->toScale(2), 'no negative zero in stored values');
        $this->assertSame('11.66400', Decimal::of('11.664')->toScale(5));
        $this->assertSame('0.00000', Decimal::zero()->toScale(5));
    }

    public function test_json_and_string_representations(): void
    {
        $d = Decimal::of('11.664');
        $this->assertSame('"11.664"', json_encode($d));
        $this->assertSame('11.664', (string) $d);
    }

    // ------------------------------------------------------------------ invariants over many random values

    public function test_rounding_invariants_hold_for_random_values(): void
    {
        mt_srand(20261129);
        $modes = RoundingMode::cases();

        for ($i = 0; $i < 1500; $i++) {
            $int = (string) mt_rand(0, 99999);
            $frac = '';
            for ($k = mt_rand(0, 7); $k > 0; $k--) {
                $frac .= (string) mt_rand(0, 9);
            }
            $value = Decimal::of((mt_rand(0, 1) ? '-' : '').$int.($frac !== '' ? ".{$frac}" : ''));
            $scale = mt_rand(0, 4);
            $unit = Decimal::of($scale === 0 ? '1' : '0.'.str_repeat('0', $scale - 1).'1');

            foreach ($modes as $mode) {
                $r = $value->round($scale, $mode);

                $this->assertLessThanOrEqual($scale, $r->scale(), "scale for {$value} {$mode->value}");
                $this->assertTrue($r->sub($value)->abs()->lt($unit), "within one unit: {$value} → {$r} ({$mode->value}, scale {$scale})");

                match ($mode) {
                    RoundingMode::Down => $this->assertTrue($r->abs()->lte($value->abs()), "down: {$value}→{$r}"),
                    RoundingMode::Up => $this->assertTrue($r->abs()->gte($value->abs()), "up: {$value}→{$r}"),
                    RoundingMode::Floor => $this->assertTrue($r->lte($value), "floor: {$value}→{$r}"),
                    RoundingMode::Ceiling => $this->assertTrue($r->gte($value), "ceiling: {$value}→{$r}"),
                    default => $this->assertTrue($r->sub($value)->abs()->mul(2)->lte($unit), "nearest: {$value}→{$r} ({$mode->value}, scale {$scale})"),
                };
            }

            // sum/difference round-trip, exactly
            $other = Decimal::of((string) mt_rand(0, 9999).'.'.mt_rand(0, 999));
            $this->assertTrue($value->add($other)->sub($other)->eq($value), "({$value}+{$other})-{$other}");
        }
    }

    public function test_division_then_multiplication_is_consistent_to_the_rounding_unit(): void
    {
        mt_srand(7);
        for ($i = 0; $i < 500; $i++) {
            $a = Decimal::of((string) mt_rand(1, 999999).'.'.mt_rand(0, 99));
            $b = Decimal::of((string) mt_rand(1, 9999).'.'.mt_rand(0, 9));
            $q = $a->div($b, 6);
            // |a - q·b| ≤ b · unit/2
            $err = $a->sub($q->mul($b))->abs();
            $this->assertTrue($err->mul(2)->lte($b->mul('0.000001')), "{$a} / {$b} = {$q}");
        }
    }
}
