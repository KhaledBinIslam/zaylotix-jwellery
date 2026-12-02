<?php

namespace Tests\Feature\Tools;

use App\Support\OldGold\OldGoldService;
use App\Support\Tenancy;
use Tests\Feature\OldGold\OldGoldTestCase;

/**
 * DEVELOPER TOOL, skipped unless INERTIA_FIXTURES is set. Opens the old-gold pages (and the POS with its old-gold section)
 * through the real controllers with real transactions and writes each Inertia page object as JSON, so
 * resources/js/__tests__/appOldGoldFromControllerProps.test.js renders the REAL Vue pages with exactly those props.
 *
 *   (PowerShell, D:\jwellery)  $env:INERTIA_FIXTURES='<folder>'; npx vitest run appOldGoldFromControllerProps
 */
class DumpOldGoldPropsTest extends OldGoldTestCase
{
    public function test_dump_old_gold_page_props(): void
    {
        $dir = getenv('INERTIA_FIXTURES');
        if (! $dir) {
            $this->markTestSkipped('Developer tool: set INERTIA_FIXTURES to a folder to dump page props.');
        }
        @mkdir($dir, 0777, true);

        $this->shop->forceFill(['name' => 'রহমান জুয়েলার্স', 'name_en' => 'Rahman Jewellers', 'address' => 'তাঁতীবাজার, ঢাকা'])->save();
        $party = $this->customer(['name' => 'রহিমা বেগম', 'phone' => '01711000111']);
        $buy = $this->buy(['party_id' => $party->id, 'lines' => [$this->lineA(['description' => 'পুরাতন চুড়ি']), $this->lineB()],
            'payments' => [['method' => 'cash', 'amount' => '100000'], ['method' => 'bkash', 'amount' => '57644.61', 'reference' => 'BK7']]]);
        $cancelled = $this->buy(['party_id' => $party->id, 'lines' => [$this->lineA()], 'payments' => $this->cash('106400')]);
        $this->actAs($this->owner);
        OldGoldService::cancel($cancelled, 'ভুল ওজন', $this->owner);
        $piece = $this->piece22();
        $inv = $this->issue(['items' => [['item_id' => $piece->id]], 'party_id' => $party->id, 'payments' => $this->cash('13100'), 'old_gold' => ['lines' => [$this->lineA()]]]);
        $exchange = \App\Models\OldGoldTransaction::where('invoice_id', $inv->id)->first();
        Tenancy::clear();

        $pages = [
            'App_OldGold_Index' => '/app/old-gold',
            'App_OldGold_Create' => '/app/old-gold/create',
            'App_OldGold_Show' => "/app/old-gold/{$buy->id}",
            'App_OldGold_Show_Cancelled' => "/app/old-gold/{$cancelled->id}",
            'App_OldGold_Show_Exchange' => "/app/old-gold/{$exchange->id}",
            'App_OldGold_Print_A4' => "/app/old-gold/{$buy->id}/print?paper=a4",
            'App_OldGold_Print_58' => "/app/old-gold/{$buy->id}/print?paper=58",
            'App_Pos_Index_OldGold' => '/app/pos',
            'App_Invoices_Show_Exchange' => "/app/invoices/{$inv->id}",
            'App_Invoices_Print_Exchange_A4' => "/app/invoices/{$inv->id}/print?paper=a4",
            'App_Invoices_Print_Exchange_80' => "/app/invoices/{$inv->id}/print?paper=80",
            'App_Invoices_Print_Exchange_58' => "/app/invoices/{$inv->id}/print?paper=58",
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
