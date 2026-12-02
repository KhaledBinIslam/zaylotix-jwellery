<?php

namespace Tests\Feature\Tools;

use App\Models\Party;
use App\Support\LedgerScreens\LedgerActions;
use Tests\Feature\Ledger\LedgerTestCase;

/**
 * DEVELOPER TOOL, skipped unless INERTIA_FIXTURES is set. Opens the customer-ledger, accounts and khata pages through
 * the real controllers with real postings and writes each Inertia page object as JSON, so
 * resources/js/__tests__/appLedgerScreensFromControllerProps.test.js renders the REAL pages with exactly those props.
 */
class DumpLedgerScreensPropsTest extends LedgerTestCase
{
    public function test_dump_ledger_screen_props(): void
    {
        $dir = getenv('INERTIA_FIXTURES');
        if (! $dir) {
            $this->markTestSkipped('Developer tool: set INERTIA_FIXTURES to a folder to dump page props.');
        }
        @mkdir($dir, 0777, true);

        $a = new LedgerActions($this->ledger());
        $this->seedPurities($this->shop);
        $p22 = $this->purityId($this->shop, '22K');
        $party = Party::create(['name' => 'রহিমা বেগম', 'phone' => '01711000111', 'is_customer' => true]);
        $today = LedgerActions::today();
        $a->opening($party, ['kind' => 'money', 'side' => 'owes_shop', 'amount' => '125000.50', 'date' => $today], $this->owner);
        $a->collect($party, ['client_uuid' => 'd1', 'date' => $today, 'amount' => '25000', 'method' => 'cash', 'gold' => [['kind' => 'deposit', 'purity_id' => $p22, 'weight' => '11.664']]], $this->owner);
        $a->khataEntry(['client_uuid' => 'd2', 'date' => $today, 'type' => 'expense', 'category' => 'rent', 'method' => 'cash', 'amount' => '1500.25'], $this->owner);
        $firstJournal = \Illuminate\Support\Facades\DB::table('journals')->orderBy('id')->value('id');

        $pages = [
            'App_Ledger_Index' => '/app/ledger',
            'App_Ledger_Show' => "/app/ledger/{$party->id}",
            'App_Accounts_Index' => '/app/accounts',
            'App_Accounts_Show' => "/app/accounts/journals/{$firstJournal}",
            'App_Khata_Index' => '/app/khata',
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
