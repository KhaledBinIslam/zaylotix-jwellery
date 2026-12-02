<?php

namespace Tests\Feature\Reports;

use App\Support\Mortgage\MortgageService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DashboardReportWidgetsTest extends ReportsTestCase
{
    private function tiles($as = null): array
    {
        $res = $this->page('/app/home', $as);
        $res->assertOk();

        return array_column($res->viewData('page')['props']['widgets'], null, 'key');
    }

    public function test_nothing_to_show_means_no_tiles(): void
    {
        $w = $this->tiles();
        foreach (['stock.fine', 'stock.count', 'stock.slow', 'sales.month', 'mortgage.outstanding', 'mortgage.late'] as $k) {
            $this->assertArrayNotHasKey($k, $w);
        }
    }

    public function test_stock_and_sales_tiles_are_exact_and_scoped(): void
    {
        $branch = $this->createBranch($this->shop);
        $sold = $this->piece22();
        $this->piece22();
        $this->piece21(at: $branch);
        $this->issue(['items' => [['item_id' => $sold->id]], 'payments' => $this->cash('119500')]);

        $w = $this->tiles();
        $this->assertSame('15.79500', $w['stock.fine']['value']);
        $this->assertSame(['key' => 'reports.widget.netSub', 'params' => ['net' => '17.49600']], $w['stock.fine']['sub']);
        $this->assertSame('2', $w['stock.count']['value']);
        $this->assertArrayNotHasKey('stock.slow', $w);
        $this->assertSame('119500.00', $w['sales.month']['value']);

        $staff = $this->createStaff($branch, ['inventory.view', 'sales.view']);
        $sw = $this->tiles($staff);
        $this->assertSame('5.10300', $sw['stock.fine']['value']);
        $this->assertArrayNotHasKey('sales.month', $sw);            // nothing sold in that branch

        DB::table('items')->where('shop_id', $branch->id)->update(['created_at' => now()->subDays(181)]);
        $this->assertSame('1', $this->tiles()['stock.slow']['value']);

        $blind = $this->createStaff($this->shop, ['customers.view']);
        $this->assertArrayNotHasKey('stock.fine', $this->tiles($blind));
    }

    public function test_mortgage_tiles_only_with_the_feature(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-01 10:00:00', 'Asia/Dhaka'));
        try {
            $party = $this->customer();
            $this->grantFeature($this->shop, 'mortgage');
            \App\Support\Tenancy::forgetShopCache();
            $this->actAs($this->owner);
            MortgageService::open([
                'client_uuid' => (string) Str::uuid(), 'party_id' => $party->id, 'start_date' => '2026-01-01', 'maturity_date' => '2026-04-01',
                'principal' => '50000', 'disbursed_via' => 'cash', 'interest_method' => 'simple_on_outstanding', 'monthly_rate_percent' => '2',
                'day_count' => 'thirty_day_month', 'allocation' => 'interest_first',
                'items' => [['description' => 'Bala', 'purity_id' => $this->purityId($this->shop, '22K'), 'gross' => '11.664']],
            ], $this->owner);

            $w = $this->tiles();
            $this->assertSame('50000.00', $w['mortgage.outstanding']['value']);
            $this->assertSame('5033.33', $w['mortgage.interest']['value']);
            $this->assertSame('1', $w['mortgage.late']['value']);

            DB::table('shop_features')->where('shop_id', $this->shop->id)->delete();
            \App\Support\Tenancy::forgetShopCache();
            $this->assertArrayNotHasKey('mortgage.outstanding', $this->tiles());
        } finally {
            Carbon::setTestNow();
        }
    }
}
