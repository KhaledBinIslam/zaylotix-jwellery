<?php

namespace App\Support\Mortgage;

use App\Support\Math\Decimal;
use App\Support\Math\RoundingMode;
use InvalidArgumentException;

/**
 * The commercial terms of a mortgage account. Immutable.
 *
 * There is NO default interest rate, method, day-count or allocation order: the caller
 * must state them. Only the "neutral" settings default (no minimum charge, no grace, no
 * capitalisation, 2-decimal HalfUp rounding).
 *
 * ---------------------------------------------------------------------------------
 *  FORMULAS  (m = monthlyRatePercent, B = accrual base, n = whole days in the segment)
 * ---------------------------------------------------------------------------------
 *  simple_on_outstanding / flat_on_original   (B = outstanding principal / flat base)
 *      thirty_day_month   interest = B × m/100 / 30       × n  =  B × m × n / 3000
 *      actual_365         interest = B × m×12/100 / 365   × n  =  B × m × 12 × n / 36500
 *
 *  fixed_per_month   (F = fixedMonthlyAmount; B is F itself, "m" is 100%)
 *      thirty_day_month   interest = F / 30 × n            =  F × n / 30
 *      actual_365         interest = F × 12 / 365 × n      =  F × 12 × n / 365
 *
 *  The product is computed EXACTLY and divided once, so each accrual segment is rounded
 *  exactly once, to roundingScale places with roundingMode.
 */
final readonly class InterestPolicy
{
    /** Monthly interest in percent of the base (2 means 2% per month). Null for fixed_per_month. */
    public ?Decimal $monthlyRatePercent;

    /** Taka per month. Null unless the method is fixed_per_month. */
    public ?Decimal $fixedMonthlyAmount;

    /**
     * @param  mixed  $monthlyRatePercent  string|int|Decimal — REQUIRED for simple_on_outstanding and flat_on_original, ignored for fixed_per_month
     * @param  mixed  $fixedMonthlyAmount  string|int|Decimal — REQUIRED for fixed_per_month, ignored otherwise
     * @param  int  $minimumChargeDays  if the account is younger than this many days, interest is charged as if it were this old (0 = off)
     * @param  int  $graceDays  days after maturity before the account turns "overdue" (affects status only, never money)
     * @param  Capitalization  $capitalization  none (default) or monthly. LEGALLY SENSITIVE: monthly turns unpaid interest into
     *                                          interest-bearing principal; never enable it without legal/owner sign-off (see Capitalization)
     * @param  int  $roundingScale  decimal places of every accrual segment and of every accepted payment amount (0..8)
     */
    public function __construct(
        public InterestMethod $method,
        public DayCount $dayCount,
        public AllocationOrder $allocation,
        mixed $monthlyRatePercent = null,
        mixed $fixedMonthlyAmount = null,
        public int $minimumChargeDays = 0,
        public int $graceDays = 0,
        public Capitalization $capitalization = Capitalization::None,
        public int $roundingScale = 2,
        public RoundingMode $roundingMode = RoundingMode::HalfUp,
    ) {
        if ($minimumChargeDays < 0) {
            throw new InvalidArgumentException('minimumChargeDays must not be negative.');
        }
        if ($graceDays < 0) {
            throw new InvalidArgumentException('graceDays must not be negative.');
        }
        if ($roundingScale < 0 || $roundingScale > 8) {
            throw new InvalidArgumentException("roundingScale must be between 0 and 8, got {$roundingScale}.");
        }

        $rate = $monthlyRatePercent === null ? null : Decimal::of($monthlyRatePercent);
        $fixed = $fixedMonthlyAmount === null ? null : Decimal::of($fixedMonthlyAmount);

        if ($method === InterestMethod::FixedPerMonth) {
            if ($fixed === null) {
                throw new InvalidArgumentException('The fixed_per_month method requires fixedMonthlyAmount.');
            }
            $rate = null;
        } else {
            if ($rate === null) {
                throw new InvalidArgumentException("The {$method->value} method requires monthlyRatePercent.");
            }
            $fixed = null;
        }

        if ($rate !== null && $rate->isNegative()) {
            throw new InvalidArgumentException('monthlyRatePercent must not be negative.');
        }
        if ($fixed !== null && $fixed->isNegative()) {
            throw new InvalidArgumentException('fixedMonthlyAmount must not be negative.');
        }

        $this->monthlyRatePercent = $rate;
        $this->fixedMonthlyAmount = $fixed;
    }

    // ------------------------------------------------------------------ formulas

    /**
     * The amount interest is charged on while the account holds $outstanding principal and
     * $flatBase of "original" principal: outstanding (simple), flat base (flat), the fixed
     * monthly amount (fixed). Always zero when nothing is outstanding.
     */
    public function accrualBase(Decimal $outstanding, Decimal $flatBase): Decimal
    {
        if (! $outstanding->isPositive()) {
            return Decimal::zero();
        }

        return match ($this->method) {
            InterestMethod::SimpleOnOutstanding => $outstanding,
            InterestMethod::FlatOnOriginal => $flatBase,
            InterestMethod::FixedPerMonth => $this->fixedMonthlyAmount,
        };
    }

    /**
     * Interest on $base for $days whole days (see the class docblock for the formulas),
     * rounded ONCE to roundingScale. Zero for zero/negative days or a zero base.
     */
    public function interestFor(Decimal $base, int $days): Decimal
    {
        if ($days <= 0 || $base->isZero()) {
            return Decimal::zero();
        }

        $percent = $this->method === InterestMethod::FixedPerMonth ? Decimal::of(100) : $this->monthlyRatePercent;

        [$monthsPerYearFactor, $divisor] = match ($this->dayCount) {
            DayCount::ThirtyDayMonth => [1, 3000],     // % ÷ 100 ÷ 30
            DayCount::Actual365 => [12, 36500],        // % × 12 ÷ 100 ÷ 365
        };

        return $base->mul($percent)->mul($monthsPerYearFactor)->mul($days)
            ->div($divisor, $this->roundingScale, $this->roundingMode);
    }

    // ------------------------------------------------------------------ (de)serialisation

    /** @return array<string, string|int|null> */
    public function toArray(): array
    {
        return [
            'method' => $this->method->value,
            'monthly_rate_percent' => $this->monthlyRatePercent?->toString(),
            'fixed_monthly_amount' => $this->fixedMonthlyAmount?->toString(),
            'day_count' => $this->dayCount->value,
            'allocation' => $this->allocation->value,
            'minimum_charge_days' => $this->minimumChargeDays,
            'grace_days' => $this->graceDays,
            'capitalization' => $this->capitalization->value,
            'rounding_scale' => $this->roundingScale,
            'rounding_mode' => $this->roundingMode->value,
        ];
    }

    /**
     * Inverse of toArray(). `method`, `day_count` and `allocation` are required (no defaults);
     * the neutral settings fall back to the constructor defaults when absent or null.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            method: self::enum(InterestMethod::class, $data, 'method'),
            dayCount: self::enum(DayCount::class, $data, 'day_count'),
            allocation: self::enum(AllocationOrder::class, $data, 'allocation'),
            monthlyRatePercent: $data['monthly_rate_percent'] ?? null,
            fixedMonthlyAmount: $data['fixed_monthly_amount'] ?? null,
            minimumChargeDays: self::integer($data, 'minimum_charge_days', 0),
            graceDays: self::integer($data, 'grace_days', 0),
            capitalization: isset($data['capitalization']) ? self::enum(Capitalization::class, $data, 'capitalization') : Capitalization::None,
            roundingScale: self::integer($data, 'rounding_scale', 2),
            roundingMode: isset($data['rounding_mode']) ? self::enum(RoundingMode::class, $data, 'rounding_mode') : RoundingMode::HalfUp,
        );
    }

    /** @param  array<string, mixed>  $data */
    private static function integer(array $data, string $key, int $default): int
    {
        $raw = $data[$key] ?? null;

        if ($raw === null) {
            return $default;
        }
        if (is_int($raw) || (is_string($raw) && preg_match('/^\d+$/', $raw) === 1)) {
            return (int) $raw;
        }

        throw new InvalidArgumentException("'{$key}' must be a whole number.");
    }

    /**
     * @template T of \BackedEnum
     *
     * @param  class-string<T>  $enum
     * @param  array<string, mixed>  $data
     * @return T
     */
    private static function enum(string $enum, array $data, string $key): \BackedEnum
    {
        $raw = $data[$key] ?? null;
        $case = is_string($raw) || is_int($raw) ? $enum::tryFrom($raw) : null;

        if ($case === null) {
            $short = substr($enum, (int) strrpos($enum, '\\') + 1);

            throw new InvalidArgumentException("'{$key}' is missing or is not a valid {$short} value.");
        }

        return $case;
    }
}
