<?php

namespace App\Support\Dashboard;

use App\Support\Ornaments\OrnamentService;
use App\Support\Reports\Exact;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Ornaments on the home page: pieces in stock and their value at sale price (and at cost for users who manage stock).
 * The owner sees the whole business, anyone else their own branch. No feature or no pieces → no tiles ([]).
 */
class OrnamentWidgets
{
    public function permission(): ?string
    {
        return 'inventory.view';
    }

    /** @return list<array<string, mixed>> */
    public function widgets(): array
    {
        $shop = Tenancy::shop();
        if (! $shop || ! OrnamentService::enabled($shop)) {
            return [];
        }
        $user = Auth::guard('web')->user();
        $shopIds = $user?->isOwner() ? Tenancy::businessShopIds() : [Tenancy::id()];
        $row = DB::table('ornament_stocks as s')->join('ornament_products as p', 'p.id', '=', 's.product_id')
            ->where('s.business_id', $shop->businessRootId())->whereIn('s.shop_id', $shopIds)->where('s.quantity', '>', 0)
            ->selectRaw('COALESCE(SUM(s.quantity), 0) as qty')->selectRaw(Exact::sum('s.value', Exact::M, 'cost'))
            ->selectRaw(Exact::sum('s.quantity * p.sale_price', Exact::M, 'sale'))->first();
        if ((int) $row->qty === 0) {
            return [];
        }
        $tiles = [
            ['key' => 'ornaments.pieces', 'label_bn' => 'অর্নামেন্টস মজুদ (পিস)', 'label_en' => 'Ornaments in stock (pieces)', 'value' => (string) (int) $row->qty, 'format' => 'text', 'trend' => null],
            ['key' => 'ornaments.value', 'label_bn' => 'অর্নামেন্টস মজুদের মূল্য (বিক্রয় দরে)', 'label_en' => 'Ornament stock value (at sale price)', 'value' => Exact::str($row->sale, Exact::M), 'format' => 'money', 'trend' => null],
        ];
        if ($user?->hasPermission('inventory.manage')) {
            $tiles[] = ['key' => 'ornaments.cost', 'label_bn' => 'অর্নামেন্টস মজুদের মূল্য (ক্রয় দরে)', 'label_en' => 'Ornament stock value (at cost)', 'value' => Exact::str($row->cost, Exact::M), 'format' => 'money', 'trend' => null];
        }

        return $tiles;
    }
}
