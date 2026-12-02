<?php

namespace Tests\Feature\Tools;

use App\Support\Tenancy;
use Tests\Feature\Orders\OrdersTestCase;

/**
 * DEVELOPER TOOL, skipped unless INERTIA_FIXTURES is set. Opens the custom order pages through the real controllers with
 * real orders (one open with advances held, one delivered through a POS invoice, one cancelled with a refund) and writes
 * each Inertia page object as JSON, so resources/js/__tests__/appOrdersFromControllerProps.test.js renders the REAL Vue
 * pages with those props.
 *
 *   (PowerShell, D:\jwellery)  $env:INERTIA_FIXTURES='<folder>'; npx vitest run appOrdersFromControllerProps
 */
class DumpOrdersPropsTest extends OrdersTestCase
{
    public function test_dump_orders_page_props(): void
    {
        $dir = getenv('INERTIA_FIXTURES');
        if (! $dir) {
            $this->markTestSkipped('Developer tool: set INERTIA_FIXTURES to a folder to dump page props.');
        }
        @mkdir($dir, 0777, true);

        $this->shop->forceFill(['name' => 'রহমান জুয়েলার্স', 'name_en' => 'Rahman Jewellers', 'address' => 'তাঁতীবাজার, ঢাকা'])->save();
        Tenancy::forgetShopCache();
        $this->customer->forceFill(['name' => 'রহিমা বেগম'])->save();

        // open: 22K 10-12 g (estimate 101,165.98 - 121,399.18), advances 50,000 cash + 20,000 bKash held
        $open = $this->order(['description' => 'সোনার বালা ২ পিস', 'design_notes' => 'ফুলের নকশা']);
        $this->advance($open, '50000', 'cash');
        $this->advance($open, '20000', 'bkash');
        // delivered: advance 70,000 applied to a 119,500.00 sale, 49,500 paid in cash
        $done = $this->order(['description' => 'আংটি']);
        $this->advance($done, '70000', 'cash');
        $this->ready($done);
        $this->deliver($done, [['item_id' => $this->piece22()->id]], [['method' => 'cash', 'amount' => '49500']]);
        // cancelled: 5,000 advance refunded by bank
        $cancelled = $this->order(['description' => 'চেইন']);
        $this->advance($cancelled, '5000', 'cash');
        $this->cancelOrder($cancelled, ['reason' => 'গ্রাহক মত বদলেছেন', 'refund_method' => 'bank']);
        Tenancy::clear();

        $pages = [
            'App_Orders_Index' => '/app/orders',
            'App_Orders_Create' => '/app/orders/create',
            'App_Orders_Show' => "/app/orders/{$open->id}",
            'App_Orders_Show_Delivered' => "/app/orders/{$done->id}",
            'App_Orders_Show_Cancelled' => "/app/orders/{$cancelled->id}",
            'App_Orders_Print' => "/app/orders/{$open->id}/print",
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
