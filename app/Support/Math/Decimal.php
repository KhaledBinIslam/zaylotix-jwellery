<?php

namespace App\Support\Math;

use InvalidArgumentException;
use JsonSerializable;
use Stringable;

/**
 * Immutable arbitrary-precision decimal — the ONLY numeric type allowed for
 * weights, purities, rates and money in this product.
 *
 * Why not float: 0.1 + 0.2 !== 0.3, and a gold ledger that drifts by a
 * fraction of a point per transaction is a ledger nobody can reconcile.
 *
 * Design rules
 *  - Values are normalised decimal STRINGS ("1.5", "-0.025", "0"); no exponent,
 *    no trailing zeros, no "-0".
 *  - add / sub / mul are EXACT (scale grows as needed). div() requires a result
 *    scale and a rounding mode — division is the one operation that cannot be
 *    exact, so the caller must say how to resolve it.
 *  - Rounding decisions (including exact ties) are made from the exact
 *    remainder, not from "a few extra digits", so HalfUp / HalfEven are correct
 *    for every input.
 *  - Floats are rejected on purpose: by the time a float reaches this class the
 *    damage is already done.
 *  - Requires ext-bcmath.
 */
final class Decimal implements JsonSerializable, Stringable
{
    private function __construct(private readonly string $value)
    {
    }

    // ------------------------------------------------------------------ construction

    /** @param  string|int|self  $value  floats are rejected */
    public static function of(mixed $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        if (is_float($value)) {
            throw new InvalidArgumentException('Floats are not accepted as decimal input; pass a string (e.g. "11.664") or an integer.');
        }

        if (is_int($value)) {
            return new self((string) $value);
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException('Decimal input must be a string, integer or Decimal, got '.get_debug_type($value).'.');
        }

        $v = trim($value);
        if (preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/', $v, $m) !== 1) {
            throw new InvalidArgumentException("'{$value}' is not a valid decimal number.");
        }

        return new self(self::normalise($m[1] === '-' ? '-' : '', $m[2], $m[3] ?? ''));
    }

    public static function zero(): self
    {
        return new self('0');
    }

    public static function one(): self
    {
        return new self('1');
    }

    private static function normalise(string $sign, string $int, string $frac): string
    {
        $int = ltrim($int, '0');
        $int = $int === '' ? '0' : $int;
        $frac = rtrim($frac, '0');

        $abs = $frac === '' ? $int : $int.'.'.$frac;

        return ($abs === '0' ? '' : $sign).$abs;
    }

    /** Re-normalise a bcmath result. */
    private static function fromBc(string $bc): self
    {
        $sign = str_starts_with($bc, '-') ? '-' : '';
        $bc = ltrim($bc, '-');
        [$int, $frac] = array_pad(explode('.', $bc, 2), 2, '');

        return new self(self::normalise($sign, $int, $frac));
    }

    // ------------------------------------------------------------------ inspection

    public function scale(): int
    {
        $pos = strpos($this->value, '.');

        return $pos === false ? 0 : strlen($this->value) - $pos - 1;
    }

    public function sign(): int
    {
        if ($this->value === '0') {
            return 0;
        }

        return str_starts_with($this->value, '-') ? -1 : 1;
    }

    public function isZero(): bool
    {
        return $this->value === '0';
    }

    public function isNegative(): bool
    {
        return $this->sign() < 0;
    }

    public function isPositive(): bool
    {
        return $this->sign() > 0;
    }

    // ------------------------------------------------------------------ exact arithmetic

    public function add(mixed $other): self
    {
        $o = self::of($other);

        return self::fromBc(bcadd($this->value, $o->value, max($this->scale(), $o->scale())));
    }

    public function sub(mixed $other): self
    {
        $o = self::of($other);

        return self::fromBc(bcsub($this->value, $o->value, max($this->scale(), $o->scale())));
    }

    public function mul(mixed $other): self
    {
        $o = self::of($other);

        return self::fromBc(bcmul($this->value, $o->value, $this->scale() + $o->scale()));
    }

    public function neg(): self
    {
        return $this->isZero() ? $this : new self(str_starts_with($this->value, '-') ? substr($this->value, 1) : '-'.$this->value);
    }

    public function abs(): self
    {
        return $this->isNegative() ? $this->neg() : $this;
    }

    /** this × percent / 100, rounded to $scale. */
    public function percent(mixed $percent, int $scale, RoundingMode $mode = RoundingMode::HalfUp): self
    {
        return $this->mul($percent)->div(100, $scale, $mode);
    }

    // ------------------------------------------------------------------ division & rounding

    /**
     * Divide and round to $scale decimal places. Rounding (including ties) is
     * decided from the exact remainder, so the result is correct for all inputs.
     */
    public function div(mixed $divisor, int $scale, RoundingMode $mode = RoundingMode::HalfUp): self
    {
        $d = self::of($divisor);
        if ($d->isZero()) {
            throw new \DivisionByZeroError('Division by zero.');
        }
        self::assertScale($scale);

        $truncated = self::fromBc(bcdiv($this->value, $d->value, $scale));          // toward zero
        $remainder = $this->sub($truncated->mul($d));                                // exact, same sign as $this (or zero)

        if ($remainder->isZero()) {
            return $truncated;
        }

        $unit = self::unit($scale);
        // compare 2·|remainder| with |divisor|·unit  ⇒  is the true quotient below / at / above the midpoint?
        $half = $remainder->abs()->mul(2)->cmp($d->abs()->mul($unit));
        $resultSign = $this->sign() * $d->sign();

        return self::resolve($truncated, $unit, $resultSign, $half, $mode);
    }

    /** Round to $scale decimal places. */
    public function round(int $scale, RoundingMode $mode = RoundingMode::HalfUp): self
    {
        self::assertScale($scale);

        if ($this->scale() <= $scale) {
            return $this;
        }

        $truncated = self::fromBc(bcadd($this->value, '0', $scale));                 // toward zero
        $remainder = $this->sub($truncated);

        if ($remainder->isZero()) {
            return $truncated;
        }

        $unit = self::unit($scale);
        $half = $remainder->abs()->mul(2)->cmp($unit);

        return self::resolve($truncated, $unit, $this->sign(), $half, $mode);
    }

    /** Round to the nearest multiple of $step (e.g. nearest 10 taka, nearest 0.5). */
    public function roundToMultiple(mixed $step, RoundingMode $mode = RoundingMode::HalfUp): self
    {
        $s = self::of($step);
        if (! $s->isPositive()) {
            throw new InvalidArgumentException('Rounding step must be positive.');
        }

        return $this->div($s, 0, $mode)->mul($s);
    }

    /**
     * @param  int  $half  cmp(2·|remainder|, one unit): -1 below the midpoint, 0 exactly at it, 1 above
     */
    private static function resolve(self $truncated, self $unit, int $resultSign, int $half, RoundingMode $mode): self
    {
        // the value is strictly between $truncated and $truncated ± $unit (remainder is non-zero)
        $awayStep = $resultSign >= 0 ? $unit : $unit->neg();

        $goAway = match ($mode) {
            RoundingMode::Down => false,
            RoundingMode::Up => true,
            RoundingMode::Floor => $resultSign < 0,
            RoundingMode::Ceiling => $resultSign > 0,
            RoundingMode::HalfUp => $half >= 0,
            RoundingMode::HalfDown => $half > 0,
            RoundingMode::HalfEven => $half > 0 || ($half === 0 && self::roundingDigitIsOdd($truncated, $unit->scale())),
        };

        return $goAway ? $truncated->add($awayStep) : $truncated;
    }

    /**
     * Parity of the digit AT the rounding position. Must be read from a fixed-scale
     * rendering: the normalised string strips trailing zeros, so for 1.30 its last
     * character is "3" (odd) although the digit at the 2nd decimal is "0" (even).
     */
    private static function roundingDigitIsOdd(self $truncated, int $scale): bool
    {
        $digits = str_replace(['-', '.'], '', $truncated->toScale($scale, RoundingMode::Down));

        return ((int) substr($digits, -1)) % 2 === 1;
    }

    private static function unit(int $scale): self
    {
        return new self($scale === 0 ? '1' : '0.'.str_repeat('0', $scale - 1).'1');
    }

    private static function assertScale(int $scale): void
    {
        if ($scale < 0 || $scale > 40) {
            throw new InvalidArgumentException("Scale must be between 0 and 40, got {$scale}.");
        }
    }

    // ------------------------------------------------------------------ comparison

    public function cmp(mixed $other): int
    {
        $o = self::of($other);

        return bccomp($this->value, $o->value, max($this->scale(), $o->scale()));
    }

    public function eq(mixed $other): bool
    {
        return $this->cmp($other) === 0;
    }

    public function lt(mixed $other): bool
    {
        return $this->cmp($other) < 0;
    }

    public function lte(mixed $other): bool
    {
        return $this->cmp($other) <= 0;
    }

    public function gt(mixed $other): bool
    {
        return $this->cmp($other) > 0;
    }

    public function gte(mixed $other): bool
    {
        return $this->cmp($other) >= 0;
    }

    public function min(mixed $other): self
    {
        $o = self::of($other);

        return $this->lte($o) ? $this : $o;
    }

    public function max(mixed $other): self
    {
        $o = self::of($other);

        return $this->gte($o) ? $this : $o;
    }

    // ------------------------------------------------------------------ output

    /** Normalised value: "11.664", "-0.025", "0". */
    public function toString(): string
    {
        return $this->value;
    }

    /**
     * Fixed number of decimals for persistence/display, e.g. toScale(2) → "1250.50".
     * Rounds (default HalfUp) if the value has more decimals than $scale.
     */
    public function toScale(int $scale, RoundingMode $mode = RoundingMode::HalfUp): string
    {
        $rounded = $this->round($scale, $mode)->value;
        [$int, $frac] = array_pad(explode('.', $rounded, 2), 2, '');

        return $scale === 0 ? $int : $int.'.'.str_pad($frac, $scale, '0');
    }

    public function __toString(): string
    {
        return $this->value;
    }

    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
