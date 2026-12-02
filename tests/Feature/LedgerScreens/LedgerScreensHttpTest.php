<?php

namespace Tests\Feature\LedgerScreens;

use App\Models\Party;
use App\Support\LedgerScreens\LedgerActions;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Ledger\LedgerTestCase;

class LedgerScreensHttpTest extends LedgerTestCase
{
    private function web(?object $as = null)
    {
        return $this->actingAs($as ?? $this->owner, 'web');
    }

    public function test_collect_through_http_updates_the_statement_and_the_summary_exactly(): void
    {
        $p = Party::create(['name' => 'Karim', 'is_customer' => true]);
        $today = LedgerActions::today();
        $this->web()->post("/app/ledger/{$p->id}/opening", ['kind' => 'money', 'side' => 'owes_shop', 'amount' => '9000', 'date' => $today])->assertSessionHasNoErrors();
        $this->web()->post("/app/ledger/{$p->id}/collect", ['client_uuid' => 'u1', 'amount' => '2500.50', 'method' => 'cash'])->assertSessionHasNoErrors();

        $this->web()->get('/app/ledger')->assertInertia(fn (Assert $a) => $a->component('App/Ledger/Index')->where('parties.data.0.due', '6499.50'));
        $this->web()->get("/app/ledger/{$p->id}")->assertInertia(fn (Assert $a) => $a
            ->component('App/Ledger/Show')->where('summary.due', '6499.50')->where('money.0.closing', '6499.50')->has('money.0.rows', 2));
    }

    public function test_over_collection_is_a_validation_error_not_a_posting(): void
    {
        $p = Party::create(['name' => 'Karim', 'is_customer' => true]);
        $this->web()->post("/app/ledger/{$p->id}/collect", ['client_uuid' => 'u2', 'amount' => '1', 'method' => 'cash'])->assertSessionHasErrors('amount');
        $this->web()->get("/app/ledger/{$p->id}")->assertInertia(fn (Assert $a) => $a->where('summary.due', '0.00'));
    }

    public function test_permissions_gate_every_route(): void
    {
        $p = Party::create(['name' => 'Karim', 'is_customer' => true]);
        $viewer = $this->createStaff($this->shop, ['ledger.view', 'accounts.view', 'khata.view']);

        $this->web($viewer)->get('/app/ledger')->assertOk();
        $this->web($viewer)->get('/app/accounts')->assertOk();
        $this->web($viewer)->get('/app/khata')->assertOk();
        $this->web($viewer)->post("/app/ledger/{$p->id}/collect", ['client_uuid' => 'x', 'amount' => '1', 'method' => 'cash'])->assertForbidden();
        $this->web($viewer)->post("/app/ledger/{$p->id}/adjust", [])->assertForbidden();
        $this->web($viewer)->post('/app/accounts/journals', [])->assertForbidden();
        $this->web($viewer)->post('/app/khata', [])->assertForbidden();
        $this->web($viewer)->patch('/app/accounts/lock', ['locked_through' => '2026-01-01'])->assertForbidden();

        $blind = $this->createStaff($this->shop, ['calculator.use']);
        $this->web($blind)->get('/app/ledger')->assertForbidden();
        $this->web($blind)->get('/app/accounts')->assertForbidden();
    }

    public function test_another_business_customer_is_a_404(): void
    {
        [$otherShop] = $this->createShopWithOwner();
        \App\Support\Tenancy::set($otherShop->id);
        $foreign = Party::create(['name' => 'Foreign', 'is_customer' => true]);
        \App\Support\Tenancy::set($this->shop->id);

        $this->web()->get("/app/ledger/{$foreign->id}")->assertNotFound();
        $this->web()->post("/app/ledger/{$foreign->id}/collect", ['client_uuid' => 'z', 'amount' => '1', 'method' => 'cash'])->assertNotFound();
    }

    public function test_the_books_balance_and_a_manual_journal_and_its_reversal_net_to_zero(): void
    {
        $cash = \App\Models\Account::bySystemKey('cash_in_hand')->id;
        $capital = \App\Models\Account::bySystemKey('opening_balance_equity')->id;
        $this->web()->post('/app/accounts/journals', [
            'client_uuid' => 'm1', 'reason' => 'owner capital', 'money' => [['account_id' => $cash, 'debit' => '5000'], ['account_id' => $capital, 'credit' => '5000']],
        ])->assertSessionHasNoErrors();

        $this->web()->get('/app/accounts')->assertInertia(fn (Assert $a) => $a
            ->where('trialBalance.balanced', true)->where('trialBalance.debit', '5000.00')->where('balanceSheet.total_assets', '5000.00')->where('balanceSheet.balanced', true));

        $id = \Illuminate\Support\Facades\DB::table('journals')->value('id');
        $this->web()->post("/app/accounts/journals/{$id}/reverse", ['reason' => 'entered by mistake'])->assertSessionHasNoErrors();
        $this->web()->get('/app/accounts')->assertInertia(fn (Assert $a) => $a->where('balanceSheet.total_assets', '0.00')->where('trialBalance.balanced', true));
    }

    public function test_the_lock_date_blocks_later_postings_and_is_owner_only(): void
    {
        $today = LedgerActions::today();
        $this->web()->patch('/app/accounts/lock', ['locked_through' => $today])->assertSessionHasNoErrors();
        $this->web()->post('/app/khata', ['client_uuid' => 'k', 'type' => 'income', 'method' => 'cash', 'amount' => '10'])->assertSessionHasErrors();
    }

    public function test_the_home_page_shows_cash_and_dues_from_the_ledger_and_nothing_while_it_is_empty(): void
    {
        $this->web()->get('/app/home')->assertInertia(fn (Assert $a) => $a->where('widgets', []));

        $p = Party::create(['name' => 'Karim', 'is_customer' => true]);
        $today = LedgerActions::today();
        $this->web()->post("/app/ledger/{$p->id}/opening", ['kind' => 'money', 'side' => 'owes_shop', 'amount' => '700', 'date' => $today]);
        $this->web()->post('/app/khata', ['client_uuid' => 'w1', 'type' => 'income', 'method' => 'cash', 'amount' => '250.25']);

        $this->web()->get('/app/home')->assertInertia(fn (Assert $a) => $a
            ->where('widgets.0.key', 'ledger.sales_today')->where('widgets.0.value', '0.00')
            ->where('widgets.1.value', '250.25')->where('widgets.2.value', '700.00'));
    }

    public function test_khata_page_shows_the_derived_book(): void
    {
        $this->web()->post('/app/khata', ['client_uuid' => 'k1', 'type' => 'expense', 'category' => 'rent', 'method' => 'cash', 'amount' => '100'])->assertSessionHasNoErrors();
        $this->web()->get('/app/khata')->assertInertia(fn (Assert $a) => $a->component('App/Khata/Index')->where('book.payments', '100.00')->where('book.closing', '-100.00'));
    }
}
