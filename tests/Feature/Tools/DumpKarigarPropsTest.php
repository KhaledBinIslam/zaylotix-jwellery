<?php

namespace Tests\Feature\Tools;

use App\Support\Tenancy;
use Tests\Feature\Karigar\KarigarTestCase;

/**
 * DEVELOPER TOOL, skipped unless INERTIA_FIXTURES is set. Opens the karigar / work order pages through the real controllers
 * with real orders (one open with gold still with the karigar, one completed over the limit) and writes each Inertia page
 * object as JSON, so resources/js/__tests__/appKarigarFromControllerProps.test.js renders the REAL Vue pages with those props.
 *
 *   (PowerShell, D:\jwellery)  $env:INERTIA_FIXTURES='<folder>'; npx vitest run appKarigarFromControllerProps
 */
class DumpKarigarPropsTest extends KarigarTestCase
{
    public function test_dump_karigar_page_props(): void
    {
        $dir = getenv('INERTIA_FIXTURES');
        if (! $dir) {
            $this->markTestSkipped('Developer tool: set INERTIA_FIXTURES to a folder to dump page props.');
        }
        @mkdir($dir, 0777, true);

        $this->shop->forceFill(['name' => 'রহমান জুয়েলার্স', 'name_en' => 'Rahman Jewellers', 'address' => 'তাঁতীবাজার, ঢাকা'])->save();
        Tenancy::forgetShopCache();
        $this->karigar->forceFill(['name' => 'কালাম কারিগর'])->save();

        // open: 50 g 24K issued, 49.5 g finished received into stock -> 0.5 g still with the karigar, wage 4,950.00 owed
        $open = $this->order(['description' => 'সোনার বালা ২ পিস']);
        $this->issue($open);
        $this->receiveFinished($open, '49.5', '24K', null, ['to_stock' => true, 'category_id' => $this->categoryId($this->shop), 'name_bn' => 'সোনার বালা']);
        // completed over the limit: 10 g issued, 9 g back -> 1 g = 10% of an allowed 2%, accepted
        $done = $this->order(['description' => 'আংটি', 'wage_type' => 'fixed', 'wage_value' => '1500']);
        $this->issue($done, '10');
        $this->receiveFinished($done, '9');
        $this->op('complete', $done, ['date' => '2026-05-21', 'accept_over_limit' => true]);
        // karat change: 11 g 24K issued, a 12 g 22K piece (fine 11) made with alloy
        $karat = $this->order(['description' => 'চুড়ি ২২ক'], null, null, $this->makeKarigar($this->shop, ['name' => 'রফিক কারিগর']));   // own karigar: keeps the other pages' totals
        $this->issue($karat, '11');
        $this->receiveFinished($karat, '12', '22K');
        Tenancy::clear();

        $pages = [
            'App_Karigars_Index' => '/app/karigars',
            'App_Karigars_Show' => "/app/karigars/{$this->karigar->id}",
            'App_WorkOrders_Index' => '/app/work-orders',
            'App_WorkOrders_Create' => '/app/work-orders/create',
            'App_WorkOrders_Show' => "/app/work-orders/{$open->id}",
            'App_WorkOrders_Show_Completed' => "/app/work-orders/{$done->id}",
            'App_WorkOrders_Show_KaratChange' => "/app/work-orders/{$karat->id}",
            'App_WorkOrders_Print' => "/app/work-orders/{$open->id}/print",
        ];
        foreach ($pages as $name => $url) {
            $this->flushSession();
            $this->app['auth']->forgetGuards();
            $response = $this->actingAs($this->owner, 'web')->get($url);
            $response->assertOk();
            file_put_contents("{$dir}/{$name}.json", json_encode($response->viewData('page'), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $this->assertFileExists("{$dir}/{$name}.json");
        }
    }
}
