<?php

namespace App\Support\Inventory;

use App\Models\Item;
use App\Models\Scopes\TenantScope;
use App\Support\Math\Decimal;
use Illuminate\Database\Eloquent\Builder;

/**
 * Counts and weights of stock, summed EXACTLY with Decimal in PHP (a SQL SUM would be a binary float on SQLite).
 * Weights are grams as decimal strings.
 */
final class StockTotals
{
    /** @return array{count: int, net_weight: string, fine_weight: string} */
    public static function of(Builder $items): array
    {
        $count = 0;
        $net = Decimal::zero();
        $fine = Decimal::zero();
        foreach ($items->reorder()->without(['category', 'purity'])->select(['id', 'net_weight', 'fine_weight'])->cursor() as $row) {
            $count++;
            $net = $net->add($row->net_weight);
            $fine = $fine->add($row->fine_weight);
        }

        return ['count' => $count, 'net_weight' => $net->toString(), 'fine_weight' => $fine->toString()];
    }

    /**
     * Totals per branch / category / purity, over the given statuses, for the given branches (default: all of the business).
     *
     * @param  'shop_id'|'category_id'|'purity_id'  $by
     * @param  list<int>  $shopIds
     * @param  list<string>  $statuses
     * @return array<int, array{count: int, net_weight: string, fine_weight: string}>
     */
    public static function by(string $by, array $shopIds, array $statuses = Item::ON_HAND): array
    {
        if (! in_array($by, ['shop_id', 'category_id', 'purity_id'], true)) {
            throw new \InvalidArgumentException('Totals can be grouped by shop_id, category_id or purity_id.');
        }

        $acc = [];
        $rows = Item::withoutGlobalScope(TenantScope::class)->whereIn('shop_id', $shopIds)->whereIn('status', $statuses)
            ->select(['id', $by, 'net_weight', 'fine_weight'])->cursor();
        foreach ($rows as $row) {
            $k = $row->{$by};
            $acc[$k] ??= ['count' => 0, 'net' => Decimal::zero(), 'fine' => Decimal::zero()];
            $acc[$k]['count']++;
            $acc[$k]['net'] = $acc[$k]['net']->add($row->net_weight);
            $acc[$k]['fine'] = $acc[$k]['fine']->add($row->fine_weight);
        }

        return array_map(fn ($a) => ['count' => $a['count'], 'net_weight' => $a['net']->toString(), 'fine_weight' => $a['fine']->toString()], $acc);
    }
}
