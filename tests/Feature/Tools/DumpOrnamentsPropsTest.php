<?php

namespace Tests\Feature\Tools;

use App\Support\Ornaments\OrnamentService;
use App\Support\Sales\InvoiceService;
use App\Support\Tenancy;
use Tests\Feature\Ornaments\OrnamentTestCase;

/**
 * DEVELOPER TOOL, skipped unless INERTIA_FIXTURES is set. Opens the ornament pages, the POS (ornament section on), invoices
 * with ornament lines (ornaments-only and mixed, A4/80/58 prints), the Sales and Stock reports and Home through the real
 * controllers and writes each Inertia page object as JSON, so resources/js/__tests__/appOrnamentsFromControllerProps.test.js
 * renders the REAL Vue pages with exactly those props.
 *
 *   (PowerShell, D:\jwellery)  $env:INERTIA_FIXTURES='<folder>'; npx vitest run appOrnamentsFromControllerProps
 */
class DumpOrnamentsPropsTest extends OrnamentTestCase
{
    public function test_dump_ornament_page_props(): void
    {
        $dir = getenv('INERTIA_FIXTURES');
        if (! $dir) {
            $this->markTestSkipped('Developer tool: set INERTIA_FIXTURES to a folder to dump page props.');
        }
        @mkdir($dir, 0777, true);

        $this->shop->forceFill(['name' => 'রহমান জুয়েলার্স', 'name_en' => 'Rahman Jewellers', 'address' => 'তাঁতীবাজার, ঢাকা'])->save();
        $this->setShop($this->shop, ['pricing' => ['vat_rate' => '5', 'vat_base' => 'all', 'round_step' => '10']]);
        $branch = $this->createBranch($this->shop, ['name' => 'মিরপুর শাখা']);
        $this->enableOrnaments($branch);
        [$a, $b] = $this->twoProducts();
        $this->actAs($this->owner);
        OrnamentService::updateProduct($b, ['low_stock_level' => '10'], $this->owner);
        OrnamentService::transfer($a, $branch->id, '2', $this->uuid(), $this->owner, 'শাখায়');
        $party = $this->customer(['name' => 'রহিমা বেগম', 'phone' => '01711000111']);
        $ring = $this->piece22(attrs: ['name_bn' => 'সোনার আংটি']);

        $orn = $this->issue(['ornaments' => [['product_id' => $a->id, 'quantity' => '3', 'discount' => '100'], ['product_id' => $b->id, 'quantity' => '2']],
            'payments' => $this->cash('5360')]);
        $mixed = $this->issue(['items' => [['item_id' => $ring->id]], 'ornaments' => [['product_id' => $a->id, 'quantity' => '1']],
            'party_id' => $party->id, 'payments' => $this->cash('100000')]);
        Tenancy::clear();

        $pages = [
            'App_Ornaments_Index' => '/app/ornaments',
            'App_Ornaments_Show' => "/app/ornaments/{$a->id}",
            'App_Ornaments_Labels' => "/app/ornaments/labels?ids[]={$a->id}&ids[]={$b->id}&copies=2",
            'App_Pos_Index_Ornaments' => '/app/pos',
            'App_Invoices_Show_Ornaments' => "/app/invoices/{$orn->id}",
            'App_Invoices_Show_Mixed' => "/app/invoices/{$mixed->id}",
            'App_Invoices_Print_A4_Mixed' => "/app/invoices/{$mixed->id}/print?paper=a4",
            'App_Invoices_Print_80_Ornaments' => "/app/invoices/{$orn->id}/print?paper=80",
            'App_Invoices_Print_58_Mixed' => "/app/invoices/{$mixed->id}/print?paper=58",
            'App_Reports_Sales_Ornaments' => '/app/reports/sales',
            'App_Reports_Stock_Ornaments' => '/app/reports/stock',
            'App_Home_Ornaments' => '/app/home',
        ];
        foreach ($pages as $name => $url) {
            $this->flushSession();
            $this->app['auth']->forgetGuards();
            Tenancy::clear();
            $response = $this->actingAs($this->owner, 'web')->get($url);
            $response->assertOk();
            file_put_contents("{$dir}/{$name}.json", json_encode($response->viewData('page'), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $this->assertFileExists("{$dir}/{$name}.json");
        }
        unset($pages, $orn, $mixed);
        $this->assertTrue(InvoiceService::writing() === false);
    }
}
