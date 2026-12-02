<?php

namespace App\Support\Dashboard;

use App\Models\Item;
use App\Support\Reports\Exact;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Stock in hand on the owner's home page: pieces, fine grams and net grams on hand (exact strings, summed in SQL through
 * LedgerSql), and — only when such pieces really exist — how many have been in stock for more than 180 days.
 * The owner sees the whole business; anyone else their own branch. No stock → no tiles.
 */
class StockWidgets
{
    public const SLOW_DAYS = 180;

    public function permission(): ?string
    {
        return 'inventory.view';
    }

    /** @return list<array<string, mixed>> */
    public function widgets(): array
    {
        $shop = Tenancy::shop();
        $user = Auth::guard('web')->user();
        $shopIds = $user?->isOwner() ? Tenancy::businessShopIds() : [Tenancy::id()];
        $q = fn () => DB::table('items')->where('business_id', $shop->businessRootId())->whereIn('shop_id', $shopIds)->whereIn('status', Item::ON_HAND);
        $row = $q()->selectRaw('COUNT(*) as n')->selectRaw(Exact::sum('net_weight', Exact::G, 'net'))->selectRaw(Exact::sum('fine_weight', Exact::G, 'fine'))->first();
        if ((int) $row->n === 0) {
            return [];
        }
        $net = Exact::str($row->net, Exact::G);
        $fine = Exact::str($row->fine, Exact::G);

        $tiles = [
            ['key' => 'stock.fine', 'label_bn' => 'মজুদ স্বর্ণ (বিশুদ্ধ, গ্রাম)', 'label_en' => 'Stock gold (fine, grams)', 'value' => $fine, 'format' => 'text',
                'sub' => ['key' => 'reports.widget.netSub', 'params' => ['net' => $net]], 'trend' => null],
            ['key' => 'stock.count', 'label_bn' => 'মজুদ গহনা (পিস)', 'label_en' => 'Pieces in stock', 'value' => (string) $row->n, 'format' => 'text', 'trend' => null],
        ];

        $slow = $q()->where('created_at', '<', now()->subDays(self::SLOW_DAYS))->count();
        if ($slow > 0) {
            $tiles[] = ['key' => 'stock.slow', 'label_bn' => '১৮০ দিনের বেশি মজুদে', 'label_en' => 'In stock over 180 days', 'value' => (string) $slow, 'format' => 'text',
                'sub' => ['key' => 'reports.widget.slowSub'], 'tone' => 'accent', 'trend' => null];
        }

        return $tiles;
    }
}
