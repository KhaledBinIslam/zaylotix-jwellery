<?php

namespace App\Support\Dashboard;

use App\Support\Reports\Exact;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Sales this month on the owner's home page: grand total of POSTED invoices issued from the 1st of this month through
 * today (Asia/Dhaka), with the invoice count. Cancelled invoices are not sales. No invoice this month → no tile.
 */
class SalesWidgets
{
    public function permission(): ?string
    {
        return 'sales.view';
    }

    /** @return list<array<string, mixed>> */
    public function widgets(): array
    {
        $user = Auth::guard('web')->user();
        $shopIds = $user?->isOwner() ? Tenancy::businessShopIds() : [Tenancy::id()];
        $today = now('Asia/Dhaka')->format('Y-m-d');
        $row = DB::table('invoices')->where('business_id', Tenancy::shop()->businessRootId())->whereIn('shop_id', $shopIds)
            ->where('status', 'posted')->whereBetween('issue_date', [substr($today, 0, 8).'01', $today])
            ->selectRaw('COUNT(*) as n')->selectRaw(Exact::sum('grand_total', Exact::M, 'total'))->first();
        if ((int) $row->n === 0) {
            return [];
        }

        return [[
            'key' => 'sales.month', 'label_bn' => 'এই মাসের বিক্রি', 'label_en' => 'Sales this month', 'value' => Exact::str($row->total, Exact::M),
            'format' => 'money', 'sub' => ['key' => 'reports.widget.invoicesSub', 'params' => ['count' => (string) $row->n]], 'trend' => null,
        ]];
    }
}
