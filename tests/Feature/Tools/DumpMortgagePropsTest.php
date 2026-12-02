<?php

namespace Tests\Feature\Tools;

use App\Support\Tenancy;
use Tests\Feature\Mortgage\MortgageTestCase;

/**
 * DEVELOPER TOOL, skipped unless INERTIA_FIXTURES is set. Opens the mortgage pages through the real controllers with real
 * loans (one active with a payment and an extension, one redeemed) and writes each Inertia page object as JSON, so
 * resources/js/__tests__/appMortgageFromControllerProps.test.js renders the REAL Vue pages with exactly those props.
 *
 *   (PowerShell, D:\jwellery)  $env:INERTIA_FIXTURES='<folder>'; npx vitest run appMortgageFromControllerProps
 */
class DumpMortgagePropsTest extends MortgageTestCase
{
    public function test_dump_mortgage_page_props(): void
    {
        $dir = getenv('INERTIA_FIXTURES');
        if (! $dir) {
            $this->markTestSkipped('Developer tool: set INERTIA_FIXTURES to a folder to dump page props.');
        }
        @mkdir($dir, 0777, true);

        $this->shop->forceFill(['name' => 'রহমান জুয়েলার্স', 'name_en' => 'Rahman Jewellers', 'address' => 'তাঁতীবাজার, ঢাকা'])->save();
        $this->shop->forceFill(['settings' => array_replace_recursive($this->shop->settings ?? [], ['mortgage' => ['agreement_text' => 'দোকানের নিজের লেখা শর্ত']])])->save();
        Tenancy::forgetShopCache();
        $this->party->forceFill(['name' => 'রহিমা বেগম'])->save();

        $active = $this->open(['maturity_date' => '2026-12-01', 'items' => [['description' => 'সোনার বালা', 'purity_id' => $this->purityId($this->shop, '22K'), 'gross' => '11.664', 'appraised_value' => '120000']]]);
        $this->op('pay', $active, ['date' => '2026-01-31', 'amount' => '3000', 'method' => 'cash']);
        $this->op('renew', $active, ['date' => '2026-02-15', 'kind' => 'extension', 'new_maturity' => '2027-01-01']);
        $closed = $this->open();
        $this->op('redeem', $closed, ['date' => '2026-01-31', 'amount' => '51000.00', 'method' => 'bank']);
        Tenancy::clear();

        $pages = [
            'App_Mortgages_Index' => '/app/mortgages',
            'App_Mortgages_Create' => '/app/mortgages/create',
            'App_Mortgages_Show' => "/app/mortgages/{$active->id}",
            'App_Mortgages_Show_Redeemed' => "/app/mortgages/{$closed->id}",
            'App_Mortgages_Statement' => "/app/mortgages/{$active->id}/statement?as_of=2026-03-02",
            'App_Mortgages_Print_Agreement' => "/app/mortgages/{$active->id}/print?doc=agreement",
            'App_Mortgages_Print_Receipt' => "/app/mortgages/{$active->id}/print?doc=receipt",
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
