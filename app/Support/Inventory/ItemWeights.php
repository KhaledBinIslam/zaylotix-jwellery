<?php

namespace App\Support\Inventory;

use App\Support\Gold\Purity;
use App\Support\Gold\Weight;
use App\Support\Math\Decimal;
use InvalidArgumentException;

/**
 * The weight arithmetic of one stocked piece — pure PHP on exact decimals, no framework, no database.
 *
 *      net  = gross − stone                       (exact)
 *      fine = net × fineness                      (rounded ONCE to 5 decimals, HALF_UP — App\Support\Gold\Purity::fineWeight)
 *
 * Every weight is GRAMS with at most 5 decimals (what DECIMAL(16,5) stores), so a value that passes here is stored
 * exactly. A traditional weight typed as bhori / ana / ratti / point is converted to grams by the pricing library
 * (ShopPricing::weight → Weight) BEFORE it gets here; a fractional point is the only input that needs a sixth decimal
 * and is rounded there, once.
 *
 * Nothing in this class touches a float.
 */
final class ItemWeights
{
    /** A typo guard, not a physical limit: 99,999.99999 g is almost a hundred kilograms for one piece. */
    public const MAX_GRAMS = '99999.99999';

    public const SCALE = Weight::DB_SCALE;

    private function __construct()
    {
    }

    /**
     * A weight in grams: a plain non-negative decimal with at most 5 decimals, no larger than MAX_GRAMS.
     *
     * @throws InvalidWeightException
     */
    public static function grams(mixed $raw, string $field): Decimal
    {
        try {
            $value = Decimal::of(is_string($raw) ? trim($raw) : $raw);
        } catch (InvalidArgumentException) {
            throw new InvalidWeightException($field, InvalidWeightException::NOT_A_NUMBER);
        }

        if ($value->isNegative()) {
            throw new InvalidWeightException($field, InvalidWeightException::NEGATIVE);
        }
        if ($value->scale() > self::SCALE) {
            throw new InvalidWeightException($field, InvalidWeightException::TOO_MANY_DECIMALS);
        }
        if ($value->gt(self::MAX_GRAMS)) {
            throw new InvalidWeightException($field, InvalidWeightException::TOO_LARGE);
        }

        return $value;
    }

    /** gross − stone, exact. */
    public static function net(Decimal $gross, Decimal $stone): Decimal
    {
        return $gross->sub($stone);
    }

    /**
     * Pure-metal weight: net × fineness, rounded once to 5 decimals (HALF_UP). Delegates to the pricing library so the
     * stock and the price calculator can never disagree.
     *
     * @throws InvalidWeightException if the fineness is not in (0, 1]
     */
    public static function fine(Decimal $net, mixed $fineness): Decimal
    {
        try {
            $purity = Purity::custom('X', $fineness);
        } catch (InvalidArgumentException) {
            throw new InvalidWeightException('fineness', InvalidWeightException::BAD_FINENESS);
        }

        return $purity->fineWeight(Weight::fromGrams($net))->grams();
    }

    /**
     * The four stored weights of a piece, as 5-decimal strings.
     *
     * @return array{gross: string, stone: string, net: string, fine: string}
     *
     * @throws InvalidWeightException a refused weight (the exception names the field)
     */
    public static function compute(mixed $gross, mixed $stone, mixed $fineness): array
    {
        $g = self::grams($gross, 'gross_weight');
        $s = self::grams($stone === null || $stone === '' ? '0' : $stone, 'stone_weight');

        if (! $g->isPositive()) {
            throw new InvalidWeightException('gross_weight', InvalidWeightException::GROSS_NOT_POSITIVE);
        }
        // a piece must keep some metal: stone equal to (or heavier than) the whole piece is refused
        if ($s->gte($g)) {
            throw new InvalidWeightException('stone_weight', InvalidWeightException::STONE_NOT_LESS_THAN_GROSS);
        }

        $net = self::net($g, $s);

        return [
            'gross' => $g->toScale(self::SCALE),
            'stone' => $s->toScale(self::SCALE),
            'net' => $net->toScale(self::SCALE),
            'fine' => self::fine($net, $fineness)->toScale(self::SCALE),
        ];
    }
}
