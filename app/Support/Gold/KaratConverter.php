<?php

namespace App\Support\Gold;

use App\Support\Math\Decimal;
use InvalidArgumentException;

/**
 * The goldsmith's karat sum: "I have this much gold of this karat — what do I add to make it that karat?"
 *
 *   raise  (target > current): add gold of a HIGHER karat `a` (24K pure gold by default)
 *          add = w × (target − current) ÷ (a − target)
 *   lower  (target < current): add a LOWER karat `a` (0 = alloy/খাদ with no gold, the default)
 *          add = w × (current − target) ÷ (target − a)
 *
 * 24K CANNOT be reached by adding gold: however much pure gold goes in, the alloy already there stays there. That
 * case is answered honestly as "refine": the pure gold the piece contains, and the alloy that has to be taken out.
 *
 * Pure arithmetic on exact decimals; no rate, no database. It assumes the added pure gold is exactly 24/24 and
 * nothing is lost in melting — the screen says so.
 */
final class KaratConverter
{
    public const PURE = '24';

    /**
     * @return array{mode: 'same'|'add_gold'|'add_alloy'|'refine', add: Weight, add_karat: ?Decimal, remove: Weight,
     *               fine: Weight, alloy: Weight, total: Weight, final_karat: Decimal}
     */
    public static function convert(Weight $weight, Decimal $current, Decimal $target, ?Decimal $addKarat = null): array
    {
        $pure = Decimal::of(self::PURE);
        $grams = $weight->grams();

        if (! $grams->isPositive()) {
            throw new InvalidArgumentException('weight');
        }
        foreach ([$current, $target] as $karat) {
            if (! $karat->isPositive() || $karat->gt($pure)) {
                throw new InvalidArgumentException('karat');
            }
        }
        if ($addKarat !== null && ($addKarat->isNegative() || $addKarat->gt($pure))) {
            throw new InvalidArgumentException('add_karat');
        }

        $fine = Weight::fromGrams($grams->mul($current)->div($pure, Weight::DB_SCALE)->toString());
        $alloy = $weight->sub($fine);
        $result = [
            'mode' => 'same', 'add' => Weight::zero(), 'add_karat' => null, 'remove' => Weight::zero(),
            'fine' => $fine, 'alloy' => $alloy, 'total' => $weight, 'final_karat' => $current,
        ];

        if ($target->eq($current)) {
            return $result;
        }

        if ($target->gt($current)) {
            if ($target->eq($pure)) {
                return ['mode' => 'refine', 'remove' => $alloy, 'total' => $fine, 'final_karat' => $pure] + $result;
            }
            $with = $addKarat ?? $pure;
            if (! $with->gt($target)) {
                throw new InvalidArgumentException('add_higher');
            }
            $mode = 'add_gold';
            $amount = $grams->mul($target->sub($current))->div($with->sub($target), Weight::DB_SCALE);
        } else {
            $with = $addKarat ?? Decimal::zero();
            if (! $with->lt($target)) {
                throw new InvalidArgumentException('add_lower');
            }
            $mode = $with->isZero() ? 'add_alloy' : 'add_gold';
            $amount = $grams->mul($current->sub($target))->div($target->sub($with), Weight::DB_SCALE);
        }

        $add = Weight::fromGrams($amount->toString());
        $total = $weight->add($add);

        return [
            'mode' => $mode, 'add' => $add, 'add_karat' => $with, 'total' => $total,
            // worked back from the rounded amount, so the screen shows what the melt will really come to
            'final_karat' => $grams->mul($current)->add($amount->mul($with))->div($total->grams(), 2),
        ] + $result;
    }
}
