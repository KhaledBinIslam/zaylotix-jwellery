<?php

namespace App\Support\Dashboard;

use App\Models\Mortgage;
use App\Support\Math\Decimal;
use App\Support\Mortgage\MortgageService;
use App\Support\Mortgage\MortgageStatus;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Auth;

/**
 * Mortgages on the owner's home page — only when the business has the `mortgage` feature: principal outstanding and
 * interest due of the ACTIVE loans as of today (from the mortgage library), and, only when there really are any, how
 * many are overdue or matured. No active loan → no tiles.
 */
class MortgageWidgets
{
    public function permission(): ?string
    {
        return 'mortgage.view';
    }

    /** @return list<array<string, mixed>> */
    public function widgets(): array
    {
        $shop = Tenancy::shop();
        if (! $shop->hasFeature('mortgage')) {
            return [];
        }
        $user = Auth::guard('web')->user();
        $shopIds = $user?->isOwner() ? Tenancy::businessShopIds() : [Tenancy::id()];
        $today = MortgageService::today();
        $loans = Mortgage::withoutGlobalScopes()->where('business_id', $shop->businessRootId())->whereIn('shop_id', $shopIds)
            ->where('status', Mortgage::ACTIVE)->where('start_date', '<=', $today)->get();
        if ($loans->isEmpty()) {
            return [];
        }

        $principal = Decimal::zero();
        $interest = Decimal::zero();
        $late = 0;
        foreach ($loans as $m) {
            $st = MortgageService::statement($m, $today);
            $principal = $principal->add($st->principalOutstanding);
            $interest = $interest->add($st->interestDue);
            if (in_array($st->status, [MortgageStatus::Overdue, MortgageStatus::Matured], true)) {
                $late++;
            }
        }

        $tiles = [
            ['key' => 'mortgage.outstanding', 'label_bn' => 'বন্ধকে বাকি আসল', 'label_en' => 'Mortgage principal outstanding', 'value' => $principal->toScale(2), 'format' => 'money',
                'sub' => ['key' => 'reports.widget.loansSub', 'params' => ['count' => (string) $loans->count()]], 'trend' => null],
            ['key' => 'mortgage.interest', 'label_bn' => 'বন্ধকের পাওনা সুদ', 'label_en' => 'Mortgage interest due', 'value' => $interest->toScale(2), 'format' => 'money', 'trend' => null],
        ];
        if ($late > 0) {
            $tiles[] = ['key' => 'mortgage.late', 'label_bn' => 'মেয়াদ পেরোনো বন্ধক', 'label_en' => 'Mortgages past maturity', 'value' => (string) $late, 'format' => 'text', 'tone' => 'accent', 'trend' => null];
        }

        return $tiles;
    }
}
