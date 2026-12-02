<?php

declare(strict_types=1);

namespace App\Support\Gold\Pricing;

use App\Support\Math\Decimal;
use InvalidArgumentException;

/**
 * Input validation shared by the pricing value objects.
 *
 * Every number enters through Decimal::of(), which rejects floats, so a value that
 * passes through here was an exact string / integer / Decimal from the start.
 *
 * @internal
 */
final class Guard
{
    private function __construct()
    {
    }

    public static function nonNegative(mixed $value, string $what): Decimal
    {
        $d = Decimal::of($value);
        if ($d->isNegative()) {
            throw new InvalidArgumentException("{$what} cannot be negative, got {$d}.");
        }

        return $d;
    }

    public static function positive(mixed $value, string $what): Decimal
    {
        $d = Decimal::of($value);
        if (! $d->isPositive()) {
            throw new InvalidArgumentException("{$what} must be greater than zero, got {$d}.");
        }

        return $d;
    }

    /** A percentage that is a share of something and so cannot exceed 100. */
    public static function percentUpToHundred(mixed $value, string $what): Decimal
    {
        $d = self::nonNegative($value, $what);
        if ($d->gt(100)) {
            throw new InvalidArgumentException("{$what} cannot exceed 100, got {$d}.");
        }

        return $d;
    }
}
