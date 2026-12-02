<?php

namespace Tests\Feature\Mortgage;

use App\Models\Mortgage;
use App\Models\MortgageEvent;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Mortgage\MortgageAccount;
use App\Support\Mortgage\MortgageService;
use App\Support\Mortgage\PaymentEvent;
use App\Support\Mortgage\PrincipalIncreaseEvent;
use App\Support\Mortgage\ExtensionEvent;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Hand-computed fixtures (see MortgageTestCase for the calendar):
 *  simple 2%/month, 30-day: 31 Jan interest = 50,000 x 2 x 30 / 3000 = 1,000.00. Pay 3,000 interest-first ->
 *    interest 1,000 + principal 2,000 -> 48,000. 2 Mar interest = 48,000 x 2 x 30 / 3000 = 960.00 -> payoff 48,960.00.
 *  flat 2%: base stays 50,000 -> 2 Mar interest 1,000.00 -> payoff 49,000.00.
 *  fixed 1,000/month, 30-day: 1,000 per 30 days -> payoff 49,000.00.
 *  actual_365 2%: 31 Jan = 50,000 x 2 x 12 x 30 / 36500 = 986.3013... -> 986.30.
 */
class MortgageServiceTest extends MortgageTestCase
{
    public function test_open_posts_balanced_money_and_memo_gold(): void
    {
        $m = $this->open();
        $this->assertMatchesRegularExpression('/^BND-'.$this->shop->id.'-000001$/', $m->number);
        $j = (int) $m->journal_id;
        $this->assertSame('50000.00', $this->moneyOn($j, T::MORTGAGE_LOANS_RECEIVABLE, 'debit'));
        $this->assertSame('50000.00', $this->moneyOn($j, T::CASH_IN_HAND, 'credit'));
        $this->assertSame('10.69200', $this->fineOn($j, T::PLEDGED_ITEMS_HELD, 'in'));
        $this->assertSame('10.69200', $this->fineOn($j, T::PLEDGED_ITEMS_OBLIGATION, 'out'));
        $item = $m->items()->first();
        $this->assertSame(['11.66400', '0.00000', '11.66400', '10.69200'], [$item->gross_weight, $item->stone_weight, $item->net_weight, $item->fine_weight]);
        $this->assertSame('22K', $item->purity_code);
    }

    public function test_simple_method_hand_computed_pay_and_exact_payoff_redeem(): void
    {
        $m = $this->open();
        $e = $this->op('pay', $m, ['date' => '2026-01-31', 'amount' => '3000', 'method' => 'cash']);
        $this->assertSame(['1000.00', '2000.00'], [$e->interest_part, $e->principal_part]);
        $accrual = MortgageEvent::withoutGlobalScopes()->where('mortgage_id', $m->id)->where('type', 'interest_accrual')->first();
        $this->assertSame('1000.00', $accrual->amount);
        $this->assertSame('1000.00', $this->moneyOn((int) $accrual->journal_id, T::MORTGAGE_INTEREST_RECEIVABLE, 'debit'));
        $this->assertSame('1000.00', $this->moneyOn((int) $accrual->journal_id, T::MORTGAGE_INTEREST_INCOME, 'credit'));
        $this->assertSame('1000.00', $this->moneyOn((int) $e->journal_id, T::MORTGAGE_INTEREST_RECEIVABLE, 'credit'));
        $this->assertSame('2000.00', $this->moneyOn((int) $e->journal_id, T::MORTGAGE_LOANS_RECEIVABLE, 'credit'));

        $this->actAs($this->owner);
        $this->assertSame('48960.00', MortgageService::statement($m->fresh(), '2026-03-02')->totalPayableToRedeem->toScale(2));

        try {
            $this->op('redeem', $m, ['date' => '2026-03-02', 'amount' => '48959.99', 'method' => 'cash']);
            $this->fail('a payoff that is one paisa short must be refused');
        } catch (ValidationException $ex) {
            $this->assertArrayHasKey('amount', $ex->errors());
        }
        $r = $this->op('redeem', $m, ['date' => '2026-03-02', 'amount' => '48960.00', 'method' => 'bank']);
        $this->assertSame(['960.00', '48000.00'], [$r->interest_part, $r->principal_part]);
        $this->assertSame('10.69200', $this->fineOn((int) $r->journal_id, T::PLEDGED_ITEMS_HELD, 'out'));
        $this->assertSame('10.69200', $this->fineOn((int) $r->journal_id, T::PLEDGED_ITEMS_OBLIGATION, 'in'));
        $this->assertSame(Mortgage::REDEEMED, $m->fresh()->status);

        // everything nets to zero: receivables cleared, income = 1,960, memo gold back to zero
        $this->assertSame('0.00', $this->balance(T::MORTGAGE_LOANS_RECEIVABLE));
        $this->assertSame('0.00', $this->balance(T::MORTGAGE_INTEREST_RECEIVABLE));
        $this->assertSame('1960.00', $this->balance(T::MORTGAGE_INTEREST_INCOME));
        $this->actAs($this->owner);
        foreach ($this->ledger()->goldBalances() as $g) {
            $this->assertTrue($g->netFine()->isZero(), $g->key.' memo gold must net to zero after redemption');
        }
        $this->assertTrue($this->ledger()->trialBalance(new \DateTimeImmutable('2026-06-01'))->isBalanced());
    }

    public function test_flat_method_hand_computed(): void
    {
        $m = $this->open($this->policy(['interest_method' => 'flat_on_original']));
        $this->op('pay', $m, ['date' => '2026-01-31', 'amount' => '3000', 'method' => 'cash']);
        $this->actAs($this->owner);
        $this->assertSame('49000.00', MortgageService::statement($m->fresh(), '2026-03-02')->totalPayableToRedeem->toScale(2));
    }

    public function test_fixed_per_month_hand_computed(): void
    {
        $m = $this->open(['interest_method' => 'fixed_per_month', 'monthly_rate_percent' => null, 'fixed_monthly_amount' => '1000']);
        $e = $this->op('pay', $m, ['date' => '2026-01-31', 'amount' => '3000', 'method' => 'cash']);
        $this->assertSame('1000.00', $e->interest_part);
        $this->actAs($this->owner);
        $this->assertSame('49000.00', MortgageService::statement($m->fresh(), '2026-03-02')->totalPayableToRedeem->toScale(2));
    }

    public function test_actual_365_hand_computed(): void
    {
        $m = $this->open(['day_count' => 'actual_365']);
        $this->actAs($this->owner);
        $e = MortgageService::accrue($m, '2026-01-31', $this->owner);
        $this->assertSame('986.30', $e->amount);
    }

    public function test_principal_first_allocation_comes_from_the_library(): void
    {
        $m = $this->open(['allocation' => 'principal_first']);
        $e = $this->op('pay', $m, ['date' => '2026-01-31', 'amount' => '3000', 'method' => 'cash']);
        $this->assertSame(['0.00', '3000.00'], [$e->interest_part, $e->principal_part]);
    }

    public function test_no_implicit_compounding(): void
    {
        $m = $this->open();
        // nothing paid for 151 days: 50,000 x 2 x 151 / 3000 = 5,033.33 ; principal stays 50,000 (never capitalised)
        $this->actAs($this->owner);
        $st = MortgageService::statement($m, '2026-06-01');
        $this->assertSame('50000.00', $st->principalOutstanding->toScale(2));
        $this->assertSame('5033.33', $st->interestDue->toScale(2));
        $this->assertTrue($st->interestCapitalised->isZero());
        $this->expectException(ValidationException::class);
        $this->open(['capitalization' => 'monthly']);
    }

    public function test_policy_must_be_chosen_explicitly(): void
    {
        foreach (['interest_method', 'day_count', 'allocation', 'monthly_rate_percent'] as $k) {
            try {
                $this->open([$k => null]);
                $this->fail("{$k} missing must be refused");
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
        $this->assertSame(0, Mortgage::withoutGlobalScopes()->count());
    }

    public function test_accrual_is_idempotent_per_date_and_never_goes_back(): void
    {
        $m = $this->open();
        $this->actAs($this->owner);
        $a = MortgageService::accrue($m, '2026-01-31', $this->owner);
        $b = MortgageService::accrue($m->fresh(), '2026-01-31', $this->owner);
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, DB::table('journals')->where('source_type', 'mortgage')->where('memo', 'like', '%interest%')->count());
        $this->expectException(ValidationException::class);
        MortgageService::accrue($m->fresh(), '2026-01-15', $this->owner);
    }

    public function test_same_client_uuid_posts_once(): void
    {
        $m = $this->open();
        $input = ['date' => '2026-01-31', 'amount' => '500', 'method' => 'cash', 'client_uuid' => 'pay-1'];
        $a = $this->op('pay', $m, $input);
        $b = $this->op('pay', $m, $input);
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, MortgageEvent::withoutGlobalScopes()->where('type', 'payment')->count());

        $uuid = 'open-1';
        $x = $this->open(['client_uuid' => $uuid]);
        $y = $this->open(['client_uuid' => $uuid]);
        $this->assertSame($x->id, $y->id);
    }

    public function test_overpayment_and_full_settlement_via_pay_are_refused(): void
    {
        $m = $this->open();
        foreach (['60000', '51000'] as $amount) {   // 51,000 = exact payoff on 31 Jan -> must use redeem
            try {
                $this->op('pay', $m, ['date' => '2026-01-31', 'amount' => $amount, 'method' => 'cash']);
                $this->fail("{$amount} must be refused");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('amount', $e->errors());
            }
        }
        $this->assertSame(0, MortgageEvent::withoutGlobalScopes()->where('type', 'payment')->count());
    }

    public function test_increase_renew_extend(): void
    {
        $m = $this->open();
        $inc = $this->op('increasePrincipal', $m, ['date' => '2026-01-31', 'amount' => '10000', 'method' => 'cash']);
        $this->assertSame('10000.00', $this->moneyOn((int) $inc->journal_id, T::MORTGAGE_LOANS_RECEIVABLE, 'debit'));
        $this->op('renew', $m, ['date' => '2026-02-15', 'kind' => 'extension', 'new_maturity' => '2026-07-01']);
        $this->actAs($this->owner);
        $st = MortgageService::statement($m->fresh(), '2026-03-02');
        $this->assertSame('2026-07-01', $st->maturityDate->format('Y-m-d'));
        // 1,000 (30 d on 50,000) + 60,000 x 2 x 30 / 3000 = 1,200 -> 2,200 due
        $this->assertSame('60000.00', $st->principalOutstanding->toScale(2));
        $this->assertSame('2200.00', $st->interestDue->toScale(2));

        $this->op('renew', $m, ['date' => '2026-03-02', 'kind' => 'renewal', 'new_maturity' => '2026-09-01']);
        $this->assertSame(1, MortgageEvent::withoutGlobalScopes()->where('type', 'renewal')->count());
    }

    public function test_stored_events_replay_equals_live_computation(): void
    {
        $m = $this->open();
        $this->op('pay', $m, ['date' => '2026-01-31', 'amount' => '3000', 'method' => 'cash']);
        $this->op('increasePrincipal', $m, ['date' => '2026-02-10', 'amount' => '5000', 'method' => 'bank']);
        $this->op('renew', $m, ['date' => '2026-02-20', 'kind' => 'extension', 'new_maturity' => '2026-08-01']);
        $this->op('pay', $m, ['date' => '2026-03-15', 'amount' => '1234.56', 'method' => 'bkash', 'allocation' => 'principal_first']);

        $live = new MortgageAccount('50000', '2026-01-01', '2026-04-01', MortgageService::policyOf($m), [
            PaymentEvent::on('2026-01-31', '3000'),
            PrincipalIncreaseEvent::on('2026-02-10', '5000'),
            ExtensionEvent::on('2026-02-20', '2026-08-01'),
            PaymentEvent::on('2026-03-15', '1234.56', \App\Support\Mortgage\AllocationOrder::PrincipalFirst),
        ]);
        $this->actAs($this->owner);
        foreach (['2026-03-15', '2026-04-20', '2026-06-01'] as $d) {
            $this->assertSame($live->statement($d)->toArray(), MortgageService::statement($m->fresh(), $d)->toArray(), $d);
        }
        $this->assertEquals($live->schedule('2026-04-01'), MortgageService::account($m->fresh())->schedule('2026-04-01'));

        // booked receivable == library interest due on the last booked date
        $this->assertSame(
            MortgageService::statement($m->fresh(), '2026-03-15')->interestDue->toScale(2),
            $this->balance(T::MORTGAGE_INTEREST_RECEIVABLE),
        );
    }

    public function test_forfeit_moves_pledge_into_old_gold_stock_and_clears_receivables(): void
    {
        $m = $this->open();
        try {
            $this->op('forfeit', $m, ['date' => '2026-03-01', 'reason' => 'x']);
            $this->fail('forfeit before maturity must be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('date', $e->errors());
        }
        // 1 Jan -> 1 Apr = 90 days: 50,000 x 2 x 90 / 3000 = 3,000
        $f = $this->op('forfeit', $m, ['date' => '2026-04-01', 'reason' => 'Not redeemed']);
        $this->assertSame(['3000.00', '50000.00'], [$f->interest_part, $f->principal_part]);
        $j = (int) $f->journal_id;
        $this->assertSame('53000.00', $this->moneyOn($j, T::INVENTORY_VALUATION, 'debit'));
        $this->assertSame('10.69200', $this->fineOn($j, T::OLD_GOLD_STOCK, 'in'));
        $this->assertSame('10.69200', $this->fineOn($j, T::GOLD_PURCHASED, 'out'));
        $this->assertSame('0.00', $this->balance(T::MORTGAGE_LOANS_RECEIVABLE));
        $this->assertSame('0.00', $this->balance(T::MORTGAGE_INTEREST_RECEIVABLE));
        $this->assertSame(Mortgage::FORFEITED, $m->fresh()->status);
    }

    public function test_cancel_reverses_every_journal(): void
    {
        $m = $this->open();
        $this->actAs($this->owner);
        MortgageService::accrue($m, '2026-01-31', $this->owner);
        MortgageService::cancel($m->fresh(), 'Wrong customer', $this->owner);
        $this->assertSame(Mortgage::CANCELLED, $m->fresh()->status);
        foreach ([T::MORTGAGE_LOANS_RECEIVABLE, T::MORTGAGE_INTEREST_RECEIVABLE, T::MORTGAGE_INTEREST_INCOME, T::CASH_IN_HAND] as $k) {
            $this->assertSame('0.00', $this->balance($k), $k);
        }

        $m2 = $this->open();
        $this->op('pay', $m2, ['date' => '2026-01-31', 'amount' => '100', 'method' => 'cash']);
        $this->actAs($this->owner);
        $this->expectException(ValidationException::class);
        MortgageService::cancel($m2->fresh(), 'x', $this->owner);
    }

    public function test_operations_are_atomic(): void
    {
        $m = $this->open();
        MortgageService::$afterJournal = fn () => throw new \RuntimeException('boom');
        try {
            $this->op('pay', $m, ['date' => '2026-01-31', 'amount' => '3000', 'method' => 'cash']);
            $this->fail('expected boom');
        } catch (\RuntimeException) {
        }
        MortgageService::$afterJournal = null;
        $this->assertSame(0, MortgageEvent::withoutGlobalScopes()->count(), 'no event, not even the accrual');
        $this->assertSame(1, DB::table('journals')->count(), 'only the opening journal remains');

        $before = DB::table('journals')->count();
        MortgageService::$afterJournal = fn () => throw new \RuntimeException('boom');
        try {
            $this->open();
        } catch (\RuntimeException) {
        }
        MortgageService::$afterJournal = null;
        $this->assertSame(1, Mortgage::withoutGlobalScopes()->count());
        $this->assertSame($before, DB::table('journals')->count());
        $this->assertSame(1, (int) DB::table('document_counters')->where('type', 'mortgage')->value('last_number'), 'number given back: gapless');
    }

    public function test_immutability_triggers_refuse_raw_sql(): void
    {
        $m = $this->open();
        $this->op('pay', $m, ['date' => '2026-01-31', 'amount' => '3000', 'method' => 'cash']);
        $attempts = [
            fn () => DB::table('mortgage_events')->update(['amount' => '1']),
            fn () => DB::table('mortgage_events')->delete(),
            fn () => DB::table('mortgage_items')->update(['fine_weight' => '1']),
            fn () => DB::table('mortgage_items')->delete(),
            fn () => DB::table('mortgages')->update(['principal' => '1']),
            fn () => DB::table('mortgages')->update(['status' => 'redeemed']),   // closing needs closed_on/closed_by
            fn () => DB::table('mortgages')->delete(),
            fn () => DB::table('mortgages')->update(['capitalization' => 'monthly']),
        ];
        foreach ($attempts as $i => $try) {
            try {
                $try();
                $this->fail("raw write #{$i} must be refused");
            } catch (\Illuminate\Database\QueryException) {
                $this->assertTrue(true);
            }
        }
        $this->expectException(\LogicException::class);
        $m->fresh()->update(['notes' => 'x']);
    }

    public function test_writes_only_from_the_opening_branch_and_isolated_between_businesses(): void
    {
        $m = $this->open();
        $branch = $this->createBranch($this->shop);
        $this->actAs($this->owner, $branch);
        try {
            MortgageService::pay($m, ['client_uuid' => 'b1', 'date' => '2026-01-31', 'amount' => '100', 'method' => 'cash'], $this->owner);
            $this->fail('another branch must not change the mortgage');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('mortgage', $e->errors());
        }

        [$other, $otherOwner] = $this->business();
        $this->actAs($otherOwner);
        $this->assertNull(Mortgage::find($m->id), 'another business cannot read it');
        $this->assertSame(0, MortgageEvent::count());
        try {
            MortgageService::open($this->openInput([], $other), $otherOwner);   // party of business A
            $this->fail('a party of another business must be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('party_id', $e->errors());
        }
        Tenancy::clear();
    }
}
