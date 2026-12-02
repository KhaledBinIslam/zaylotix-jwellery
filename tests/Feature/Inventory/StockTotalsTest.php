<?php

namespace Tests\Feature\Inventory;

use App\Models\Item;
use App\Support\Inventory\StockService;
use App\Support\Inventory\StockTotals;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsInventory;
use Tests\TestCase;

/** Totals by branch / category / purity are summed with exact decimals (a SQL SUM would be binary floats on SQLite). */
class StockTotalsTest extends TestCase
{
    use RefreshDatabase, BuildsInventory;

    public function test_totals_by_branch_category_and_purity_are_exact_and_skip_sold_stock(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $branch = $this->createBranch($shop);
        $p21 = $this->purityId($shop, '21K');
        // 0.1 + 0.2 + 0.3 must be exactly 0.6 (a float sum is 0.6000000000000001)
        $this->stock($owner, ['gross_weight' => '0.1']);
        $this->stock($owner, ['gross_weight' => '0.2', 'purity_id' => $p21, 'category_id' => $this->categoryId($shop, 'chain')]);
        $this->stock($owner, ['gross_weight' => '0.3'], $branch);
        $sold = $this->stock($owner, ['gross_weight' => '50']);
        $this->actAs($owner);
        StockService::markSold($sold, 'invoice', '1', $owner->id);
        Tenancy::clear();
        $this->actAs($owner);

        $ids = Tenancy::businessShopIds();
        // main shop: 0.1 × 0.9166666667 = 0.09167 (5 dp) + 0.2 × 0.875 = 0.175 → fine 0.26667 ; net 0.1 + 0.2 = 0.3 exactly
        $byBranch = StockTotals::by('shop_id', $ids);
        $this->assertSame(['count' => 2, 'net_weight' => '0.3', 'fine_weight' => '0.26667'], $byBranch[$shop->id]);
        $this->assertSame(['count' => 1, 'net_weight' => '0.3', 'fine_weight' => '0.275'], $byBranch[$branch->id]);   // 0.3 × 0.9166666667 = 0.275
        $this->assertSame(1, StockTotals::by('category_id', $ids)[$this->categoryId($shop, 'chain')]['count']);
        $this->assertSame(1, StockTotals::by('purity_id', $ids)[$p21]['count']);
        // all three on hand: 0.1 + 0.2 + 0.3 = 0.6 exactly (a float sum is 0.6000000000000001); the sold 50 g is not counted
        $this->assertSame(3, StockTotals::of(Item::withoutGlobalScopes()->whereIn('shop_id', $ids)->whereIn('status', Item::ON_HAND))['count']);
        $this->assertSame('0.6', StockTotals::of(Item::withoutGlobalScopes()->whereIn('shop_id', $ids)->whereIn('status', Item::ON_HAND))['net_weight']);
        $this->expectException(\InvalidArgumentException::class);
        StockTotals::by('status', $ids);
    }
}
