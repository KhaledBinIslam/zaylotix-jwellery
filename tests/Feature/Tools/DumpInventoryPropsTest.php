<?php

namespace Tests\Feature\Tools;

use App\Models\StockTransfer;
use App\Support\Inventory\StockService;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsInventory;
use Tests\TestCase;

/**
 * DEVELOPER TOOL, skipped unless INERTIA_FIXTURES is set. Same idea as DumpInertiaPropsTest: opens the inventory pages
 * through the real controllers with realistic stock and writes each Inertia page object as JSON, so
 * resources/js/__tests__/appInventoryFromControllerProps.test.js can render the REAL Vue pages with exactly those props.
 *
 *   (PowerShell, D:\jwellery)  $env:INERTIA_FIXTURES='<folder>'; npx vitest run appInventoryFromControllerProps
 */
class DumpInventoryPropsTest extends TestCase
{
    use RefreshDatabase, BuildsInventory;

    public function test_dump_inventory_page_props(): void
    {
        $dir = getenv('INERTIA_FIXTURES');
        if (! $dir) {
            $this->markTestSkipped('Developer tool: set INERTIA_FIXTURES to a folder to dump page props.');
        }
        @mkdir($dir, 0777, true);

        [$shop, $owner] = $this->inventoryBusiness(['name' => 'রহমান জুয়েলার্স', 'name_en' => 'Rahman Jewellers']);
        $branch = $this->createBranch($shop, ['name' => 'রহমান – মিরপুর']);
        $checker = $this->createStaff($shop, ['inventory.view', 'inventory.approve_adjust'], ['name' => 'Karim']);
        $p22 = $this->purityId($shop, '22K');
        $p21 = $this->purityId($shop, '21K');
        $this->actingAs($owner, 'web')->post('/app/rates', ['rates' => [$p22 => '118000', $p21 => '112500'], 'source' => 'manual', 'effective_at' => now()->subMinute()->toDateTimeString()])->assertSessionHasNoErrors();

        // 1 bhori 22K; 2 bhori 3 ana 21K with a stone; an 18K piece (no rate); a sold one; one in transit; one with a pending correction
        $ring = $this->stock($owner, ['gross_weight' => '11.664', 'name_bn' => 'সোনার আংটি', 'design_no' => 'R-101', 'making_type' => 'percent_of_gold', 'making_value' => '10', 'cost_price' => '95000']);
        $chain = $this->stock($owner, ['gross_weight' => '27.378', 'stone_weight' => '0.5', 'purity_id' => $p21, 'category_id' => $this->categoryId($shop, 'chain'), 'making_type' => 'per_gram', 'making_value' => '350', 'wastage_type' => 'percent', 'wastage_value' => '7.5']);
        $this->stock($owner, ['gross_weight' => '5.5', 'purity_id' => $this->purityId($shop, '18K'), 'category_id' => $this->categoryId($shop, 'earring')]);
        $sold = $this->stock($owner, ['gross_weight' => '8']);
        $transit = $this->stock($owner, ['gross_weight' => '9.25', 'category_id' => $this->categoryId($shop, 'bangle')]);
        $this->stock($owner, ['gross_weight' => '3.1'], $branch);

        $this->actAs($owner);
        StockService::markSold($sold, 'invoice', '1001', $owner->id);
        StockService::requestTransfer($transit, $branch->id, 'মিরপুরে পাঠান', $owner->id);
        StockService::requestAdjustment($chain, ['gross_weight' => '27.4'], 'আবার ওজন করে দেখা গেছে', $owner->id);
        Tenancy::clear();

        $transfer = StockTransfer::firstOrFail();
        $pages = [
            'App_Items_Index' => ['/app/items?branch=all', $owner],
            'App_Items_Show' => ["/app/items/{$chain->id}", $checker],
            'App_Items_Show_Owner' => ["/app/items/{$ring->id}", $owner],
            'App_Items_Labels' => ["/app/items/labels?ids[]={$ring->id}", $owner],
            'App_Transfers_Index' => ['/app/transfers', $owner],
        ];
        foreach ($pages as $name => [$url, $who]) {
            $this->flushSession();
            $this->app['auth']->forgetGuards();
            $response = $this->actingAs($who, 'web')->get($url);
            $response->assertOk();
            file_put_contents("{$dir}/{$name}.json", json_encode($response->viewData('page'), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }

        // the branch's own view of the transfer waiting for it
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $res = $this->actingAs($owner, 'web')->withSession(['active_branch_id' => $branch->id])->get('/app/transfers');
        $res->assertOk();
        file_put_contents("{$dir}/App_Transfers_Index_Incoming.json", json_encode($res->viewData('page'), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        $this->assertNotNull($transfer);
        foreach ([...array_keys($pages), 'App_Transfers_Index_Incoming'] as $name) {
            $this->assertFileExists("{$dir}/{$name}.json");
        }
    }
}
