<?php

namespace Tests\Feature\Tools;

use App\Support\LedgerScreens\LedgerActions;
use App\Support\Mortgage\MortgageService;
use App\Support\OldGold\OldGoldService;
use App\Support\Sales\InvoiceService;
use App\Support\Tenancy;
use Illuminate\Support\Str;
use Tests\Feature\Reports\ReportsTestCase;

/**
 * DEVELOPER TOOL, skipped unless INERTIA_FIXTURES is set. Opens every report page (and the home page with the report
 * tiles) through the real controllers with real invoices, stock, old gold, ledger postings and a mortgage, and writes
 * each Inertia page object as JSON, so resources/js/__tests__/appReportsFromControllerProps.test.js renders the REAL Vue
 * pages with exactly those props.
 *
 *   (PowerShell, D:\jwellery)  $env:INERTIA_FIXTURES='<folder>'; npx vitest run appReportsFromControllerProps
 */
class DumpReportsPropsTest extends ReportsTestCase
{
    public function test_dump_reports_page_props(): void
    {
        $dir = getenv('INERTIA_FIXTURES');
        if (! $dir) {
            $this->markTestSkipped('Developer tool: set INERTIA_FIXTURES to a folder to dump page props.');
        }
        @mkdir($dir, 0777, true);

        $this->shop->forceFill(['name' => 'রহমান জুয়েলার্স', 'name_en' => 'Rahman Jewellers'])->save();
        $this->createBranch($this->shop, ['name' => 'মিরপুর শাখা']);
        $party = $this->customer(['name' => 'রহিমা বেগম', 'phone' => '01711000111']);
        $this->vatInvoice($party);
        $this->setShop($this->shop, ['pricing' => ['vat_rate' => '0', 'round_step' => '0']]);
        $gone = $this->issue(['items' => [['item_id' => $this->piece22()->id]], 'payments' => $this->cash('119500')]);
        $this->actAs($this->owner);
        InvoiceService::cancel($gone, 'ভুল ওজন', $this->owner);
        $this->piece22();
        $this->buy(['party_id' => $party->id, 'lines' => [$this->lineA()], 'payments' => $this->cash('106400')]);
        $cancelled = $this->buy(['party_id' => $party->id, 'lines' => [$this->lineA()], 'payments' => $this->cash('106400')]);
        $this->actAs($this->owner);
        OldGoldService::cancel($cancelled, 'ভুল', $this->owner);
        app(LedgerActions::class)->khataEntry(['client_uuid' => (string) Str::uuid(), 'date' => $this->today(), 'type' => 'expense', 'category' => 'rent', 'method' => 'cash', 'amount' => '2000'], $this->owner);
        $this->grantFeature($this->shop, 'mortgage');
        Tenancy::forgetShopCache();
        $this->actAs($this->owner);
        MortgageService::open([
            'client_uuid' => (string) Str::uuid(), 'party_id' => $party->id, 'start_date' => $this->daysAgo(120), 'maturity_date' => $this->daysAgo(30),
            'principal' => '50000', 'disbursed_via' => 'cash', 'interest_method' => 'simple_on_outstanding', 'monthly_rate_percent' => '2',
            'day_count' => 'thirty_day_month', 'allocation' => 'interest_first',
            'items' => [['description' => 'বালা', 'purity_id' => $this->purityId($this->shop, '22K'), 'gross' => '11.664']],
        ], $this->owner);
        Tenancy::clear();

        $pages = [
            'App_Reports_Index' => '/app/reports',
            'App_Reports_Sales' => '/app/reports/sales',
            'App_Reports_Stock' => '/app/reports/stock',
            'App_Reports_Dues' => '/app/reports/dues',
            'App_Reports_Mortgage' => '/app/reports/mortgage',
            'App_Reports_OldGold' => '/app/reports/old-gold',
            'App_Reports_Daily' => '/app/reports/daily',
            'App_Home_Reports' => '/app/home',
        ];
        foreach ($pages as $name => $url) {
            $response = $this->page($url);
            $response->assertOk();
            file_put_contents("{$dir}/{$name}.json", json_encode($response->viewData('page'), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $this->assertFileExists("{$dir}/{$name}.json");
        }
    }
}
