<?php

namespace Tests\Feature\Tools;

use App\Support\Sales\InvoiceService;
use App\Support\Tenancy;
use Tests\Feature\Sales\SalesTestCase;

/**
 * DEVELOPER TOOL, skipped unless INERTIA_FIXTURES is set. Opens the POS and invoice pages through the real controllers with
 * a real sale (VAT, discount, split payment, due, a cancelled invoice) and writes each Inertia page object as JSON, so
 * resources/js/__tests__/appSalesFromControllerProps.test.js renders the REAL Vue pages with exactly those props.
 *
 *   (PowerShell, D:\jwellery)  $env:INERTIA_FIXTURES='<folder>'; npx vitest run appSalesFromControllerProps
 */
class DumpSalesPropsTest extends SalesTestCase
{
    public function test_dump_sales_page_props(): void
    {
        $dir = getenv('INERTIA_FIXTURES');
        if (! $dir) {
            $this->markTestSkipped('Developer tool: set INERTIA_FIXTURES to a folder to dump page props.');
        }
        @mkdir($dir, 0777, true);

        $this->shop->forceFill(['name' => 'রহমান জুয়েলার্স', 'name_en' => 'Rahman Jewellers', 'address' => 'তাঁতীবাজার, ঢাকা', 'tin_no' => '123456789012', 'bin_no' => '000123456-0101', 'trade_license_no' => 'TRAD/DSCC/1234'])->save();
        $this->setShop($this->shop, ['pricing' => ['vat_rate' => '5', 'vat_base' => 'all', 'round_step' => '10']]);
        $ring = $this->piece22(attrs: ['name_bn' => 'সোনার আংটি']);
        $chain = $this->piece21(attrs: ['name_bn' => 'চেইন']);
        $bangle = $this->piece22(attrs: ['name_bn' => 'চুড়ি']);
        $party = $this->customer(['name' => 'রহিমা বেগম', 'phone' => '01711000111']);

        $inv = $this->issue([
            'items' => [['item_id' => $ring->id, 'discount' => '500'], ['item_id' => $chain->id, 'discount' => '0.40']],
            'party_id' => $party->id,
            'payments' => [['method' => 'cash', 'amount' => '100000'], ['method' => 'bkash', 'amount' => '50000.50', 'reference' => 'TX9']],
        ]);
        $cancelled = $this->issue(['items' => [['item_id' => $bangle->id]], 'payments' => $this->cash('125480')]);
        $this->actAs($this->owner);
        InvoiceService::cancel($cancelled, 'ভুল গহনা', $this->owner);
        Tenancy::clear();

        $pages = [
            'App_Pos_Index' => '/app/pos',
            'App_Invoices_Index' => '/app/invoices',
            'App_Invoices_Show' => "/app/invoices/{$inv->id}",
            'App_Invoices_Show_Cancelled' => "/app/invoices/{$cancelled->id}",
            'App_Invoices_Print_A4' => "/app/invoices/{$inv->id}/print?paper=a4",
            'App_Invoices_Print_80' => "/app/invoices/{$inv->id}/print?paper=80",
            'App_Invoices_Print_58' => "/app/invoices/{$inv->id}/print?paper=58",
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
