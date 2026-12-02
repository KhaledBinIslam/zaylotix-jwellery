<?php

namespace Tests\Feature\Ledger;

use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\Journal;
use App\Models\JournalGoldLine;
use App\Models\JournalMoneyLine;
use App\Support\Accounting\AccountRef;
use App\Support\Accounting\AccountType;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\InvalidJournalException;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\PartyRef;
use App\Support\Accounting\UnbalancedJournalException;
use App\Support\Accounting\Unit;
use App\Support\Ledger\Exceptions\AccountMismatchException;
use App\Support\Ledger\Exceptions\IdempotencyConflictException;
use App\Support\Ledger\Exceptions\InactiveAccountException;
use App\Support\Ledger\Exceptions\InvalidBranchException;
use App\Support\Ledger\Exceptions\InvalidPartyException;
use App\Support\Ledger\Exceptions\LedgerLockedException;
use App\Support\Ledger\Exceptions\LedgerWriteFailedException;
use App\Support\Ledger\Exceptions\NoTenantException;
use App\Support\Ledger\Exceptions\UnknownAccountException;
use App\Support\Ledger\LedgerService;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Posting: persistence round trip, library rules surfaced as refusals with nothing stored, idempotency (incl. a
 * simulated race), atomic rollback, gapless numbering, lock date, tenant isolation and account checks.
 */
class PostingTest extends LedgerTestCase
{
    private function counts(): array
    {
        return [
            'journals' => DB::table('journals')->count(),
            'money' => DB::table('journal_money_lines')->count(),
            'gold' => DB::table('journal_gold_lines')->count(),
            'counter' => (int) DB::table('journal_counters')->where('shop_id', $this->shop->id)->value('last_number'),
        ];
    }

    // ------------------------------------------------------------------ round trip

    public function test_a_money_and_gold_journal_round_trips_exactly(): void
    {
        $branch = $this->createBranch($this->shop);
        $customer = PartyRef::customer(41);

        $draft = JournalDraft::on($this->day('2026-03-05'), 'Sale with old gold part-payment')
            ->withSource('invoice', 1234)
            ->withIdempotencyKey('invoice:1234:post')
            ->withBranch($branch->id)
            ->debit($this->acc(T::CASH_IN_HAND), '60000.50')
            ->debit($this->acc(T::ACCOUNTS_RECEIVABLE), '0.07', $customer, 'balance due')
            ->credit($this->acc(T::SALES_GOLD_JEWELLERY), '55000.00')
            ->credit($this->acc(T::VAT_PAYABLE), '5000.57')
            ->goldIn($this->acc(T::OLD_GOLD_STOCK), '21k', '10.00001', '8.75001', $customer, 'old bangle')
            ->goldOut($this->acc(T::CUSTOMER_GOLD_DEPOSITS), '21K', '10.00001', '8.75001', $customer);

        $posted = $this->ledger()->post($draft, $this->owner->id);

        $this->assertNotNull($posted->id);
        $found = $this->ledger()->find((int) $posted->id);
        $this->assertNotNull($found);
        // the accounting DAY is stored, not the instant of the draft (posted_at records when it was written);
        // the source id is stored as text (string(64)), so 1234 reads back as "1234"
        $expected = array_merge($posted->toArray(), ['datetime' => '2026-03-05T00:00:00+06:00', 'source_id' => '1234']);
        $this->assertEquals($expected, $found->toArray(), 'the stored journal reads back identically');
        $this->assertSame('2026-03-05', $found->accountingDate());
        $this->assertSame((string) $branch->id, (string) $found->branchId);
        $this->assertSame('invoice', $found->sourceType);
        $this->assertSame('1234', (string) $found->sourceId);
        $this->assertSame('customer:41', $found->moneyLines[1]->party->key());
        $this->assertSame('0.07', $found->moneyLines[1]->amount->toString());
        $this->assertSame('balance due', $found->moneyLines[1]->memo);
        $this->assertSame('21K', $found->goldLines[0]->purity, 'purity code normalised');
        $this->assertSame('10.00001', $found->goldLines[0]->weightGrams->toString());
        $this->assertSame('8.75001', $found->goldLines[0]->fineGrams->toString());
        $this->assertSame('60000.57', $found->totalDebit()->toString(), '60000.50 + 0.07');

        $row = DB::table('journals')->where('id', $posted->id)->first();
        $this->assertSame($this->shop->id, (int) $row->shop_id, 'shop_id is the business root');
        $this->assertSame($branch->id, (int) $row->branch_id);
        $this->assertSame(1, (int) $row->number);
        $this->assertSame($this->owner->id, (int) $row->created_by);
        $this->assertSame(['D', 'D', 'C', 'C'], DB::table('journal_money_lines')->where('journal_id', $posted->id)->orderBy('id')->pluck('side')->all());
        $this->assertSame(['in', 'out'], DB::table('journal_gold_lines')->where('journal_id', $posted->id)->orderBy('id')->pluck('direction')->all());
    }

    public function test_a_posting_made_from_a_branch_is_stamped_with_the_business_root(): void
    {
        $branch = $this->createBranch($this->shop);
        $this->actAs($branch);

        $posted = $this->ledger()->post($this->cashSale('100.00')->withBranch($branch->id));

        $this->assertSame($this->shop->id, (int) DB::table('journals')->where('id', $posted->id)->value('shop_id'));
        $this->assertSame([$this->shop->id], DB::table('journal_money_lines')->distinct()->pluck('shop_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_one_sensitive_audit_row_carries_number_totals_and_source_but_no_line_details(): void
    {
        $this->ledger()->post(
            $this->lendTwoBhori(PartyRef::customer(7))
                ->withSource('gold_loan', 9)
                ->debit($this->acc(T::ACCOUNTS_RECEIVABLE), '500.00', PartyRef::customer(7), 'Rahim phone 01711')
                ->credit($this->acc(T::MAKING_CHARGE_INCOME), '500.00')
        );

        $logs = ActivityLog::withoutGlobalScopes()->where('action', 'ledger.post')->get();
        $this->assertCount(1, $logs);
        $log = $logs->first();
        $this->assertTrue($log->sensitive);
        $this->assertSame(1, $log->meta['number']);
        $this->assertSame('500.00', $log->meta['money_total']);
        $this->assertSame('21.38400', $log->meta['fine_grams_total']);
        $this->assertSame('gold_loan', $log->meta['source_type']);
        $this->assertSame('9', $log->meta['source_id']);
        $this->assertSame(Journal::class, $log->subject_type);
        $this->assertStringNotContainsString('01711', json_encode($log->meta), 'line memos (personal data) are not copied into the audit log');
        $this->assertStringNotContainsString('customer', json_encode($log->meta));
    }

    // ------------------------------------------------------------------ library rules: refused, nothing stored

    public function test_every_library_rule_is_refused_and_nothing_is_stored(): void
    {
        $cash = $this->acc(T::CASH_IN_HAND);
        $sales = $this->acc(T::SALES_GOLD_JEWELLERY);
        $d = $this->day('2026-03-01');

        $cases = [
            'empty' => [JournalDraft::on($d, 'x'), InvalidJournalException::class],
            'one line' => [JournalDraft::on($d, 'x')->debit($cash, '1'), InvalidJournalException::class],
            'unbalanced money' => [JournalDraft::on($d, 'x')->debit($cash, '100.00')->credit($sales, '99.99'), UnbalancedJournalException::class],
            'unbalanced gold' => [JournalDraft::on($d, 'x')
                ->goldIn($this->acc(T::GOLD_STOCK), '22K', '1', '0.9')
                ->goldOut($this->acc(T::KARIGAR_GOLD), '22K', '1', '0.89999'), UnbalancedJournalException::class],
            'no net effect' => [JournalDraft::on($d, 'x')->debit($cash, '5')->credit($cash, '5'), InvalidJournalException::class],
        ];

        foreach ($cases as $name => [$draft, $exception]) {
            try {
                $this->ledger()->post($draft);
                $this->fail("{$name}: must be refused");
            } catch (InvalidJournalException $e) {
                $this->assertInstanceOf($exception, $e, $name);
            }
        }

        $this->assertSame(['journals' => 0, 'money' => 0, 'gold' => 0, 'counter' => 0], $this->counts());
    }

    // ------------------------------------------------------------------ idempotency

    public function test_reposting_with_the_same_key_returns_the_stored_journal_and_stores_nothing_new(): void
    {
        $first = $this->ledger()->post($this->cashSale('250.00', key: 'invoice:7:post'));
        $again = $this->ledger()->post($this->cashSale('250.00', key: 'invoice:7:post'));

        $this->assertSame($first->id, $again->id);
        $this->assertSame(['journals' => 1, 'money' => 2, 'gold' => 0, 'counter' => 1], $this->counts());
        $this->assertSame(1, ActivityLog::withoutGlobalScopes()->where('action', 'ledger.post')->count(), 'a replay is not audited as a new posting');
    }

    public function test_reposting_a_key_with_different_content_is_a_conflict(): void
    {
        $this->ledger()->post($this->cashSale('250.00', key: 'invoice:7:post'));

        foreach ([
            'amount' => $this->cashSale('250.01', key: 'invoice:7:post'),
            'date' => $this->cashSale('250.00', '2026-03-02', 'invoice:7:post'),
            'memo' => $this->cashSale('250.00', key: 'invoice:7:post')->withMemo('other'),
        ] as $what => $draft) {
            try {
                $this->ledger()->post($draft);
                $this->fail("{$what}: a different journal under the same key must be refused");
            } catch (IdempotencyConflictException $e) {
                $this->assertStringContainsString("'invoice:7:post'", $e->getMessage());
            }
        }

        $this->assertSame(1, DB::table('journals')->count());
    }

    public function test_the_same_key_in_another_business_is_independent(): void
    {
        $this->ledger()->post($this->cashSale('1.00', key: 'invoice:1:post'));

        [$other] = $this->business();
        $posted = $this->ledger()->post($this->cashSale('2.00', key: 'invoice:1:post'));

        $this->assertSame(1, (int) DB::table('journals')->where('id', $posted->id)->value('number'));
        $this->assertSame($other->id, (int) DB::table('journals')->where('id', $posted->id)->value('shop_id'));
    }

    public function test_a_concurrent_post_with_the_same_key_is_resolved_by_the_unique_index(): void
    {
        // Simulates the race: this request checked for the key before the other request committed, so both
        // look-ups saw nothing; the UNIQUE(shop_id, idempotency_key) index then rejects our insert.
        $winner = $this->ledger()->post($this->cashSale('900.00', key: 'pos:55:post'));

        $racing = new class extends LedgerService
        {
            protected function findIdByIdempotencyKey(int $rootId, string $key): ?int
            {
                return null;
            }
        };

        $result = $racing->post($this->cashSale('900.00', key: 'pos:55:post'));
        $this->assertSame($winner->id, $result->id, 'the loser returns the winner\'s journal');
        $this->assertSame(['journals' => 1, 'money' => 2, 'gold' => 0, 'counter' => 1], $this->counts(), 'the losing attempt released its number');

        try {
            $racing->post($this->cashSale('901.00', key: 'pos:55:post'));
            $this->fail('a racing post with different content must be a conflict');
        } catch (IdempotencyConflictException) {
            $this->assertSame(1, DB::table('journals')->count());
        }

        $next = $this->ledger()->post($this->cashSale('1.00'));
        $this->assertSame(2, (int) DB::table('journals')->where('id', $next->id)->value('number'), 'no gap after the lost race');
    }

    // ------------------------------------------------------------------ atomicity and numbering

    public function test_a_failure_after_the_journal_row_is_inserted_leaves_nothing_behind(): void
    {
        $this->ledger()->post($this->cashSale('10.00'));
        $before = $this->counts();
        $auditBefore = ActivityLog::withoutGlobalScopes()->count();

        // force the gold-line insert (after the journal row and the money lines) to fail
        DB::unprepared("CREATE TRIGGER test_fail_gold BEFORE INSERT ON journal_gold_lines BEGIN SELECT RAISE(ABORT, 'forced failure'); END");

        try {
            $this->ledger()->post($this->lendTwoBhori(PartyRef::customer(1))->debit($this->acc(T::CASH_IN_HAND), '5')->credit($this->acc(T::SALES_GOLD_JEWELLERY), '5'));
            $this->fail('the forced failure must surface');
        } catch (LedgerWriteFailedException $e) {
            $this->assertStringNotContainsString('forced failure', $e->getMessage(), 'no raw SQL error text in the message');
            $this->assertStringContainsString('forced failure', $e->getPrevious()->getMessage());
        }

        $this->assertSame($before, $this->counts(), 'no journal, no lines and no consumed number remain');
        $this->assertSame($auditBefore, ActivityLog::withoutGlobalScopes()->count());

        DB::unprepared('DROP TRIGGER test_fail_gold');
        $next = $this->ledger()->post($this->cashSale('11.00'));
        $this->assertSame(2, (int) DB::table('journals')->where('id', $next->id)->value('number'), 'the released number is reused: no gap');
    }

    public function test_numbers_are_gapless_per_business_even_with_refusals_in_between(): void
    {
        [$a] = [$this->shop];
        $this->ledger()->post($this->cashSale('1.00'));
        try {
            $this->ledger()->post(JournalDraft::on($this->day('2026-03-01'))->debit($this->acc(T::CASH_IN_HAND), '1')->credit($this->acc(T::SALES_GOLD_JEWELLERY), '2'));
        } catch (UnbalancedJournalException) {
        }
        $this->ledger()->post($this->cashSale('2.00'));

        [$b] = $this->business();
        $this->ledger()->post($this->cashSale('3.00'));
        $this->actAs($a);
        $this->ledger()->post($this->cashSale('4.00'));

        $numbers = fn ($shopId) => DB::table('journals')->where('shop_id', $shopId)->orderBy('number')->pluck('number')->map(fn ($n) => (int) $n)->all();
        $this->assertSame([1, 2, 3], $numbers($a->id));
        $this->assertSame([1], $numbers($b->id));
        $this->assertSame(3, (int) DB::table('journal_counters')->where('shop_id', $a->id)->value('last_number'));
    }

    // ------------------------------------------------------------------ lock date

    public function test_the_lock_date_refuses_postings_on_or_before_it(): void
    {
        $this->shop->update(['settings' => ['ledger' => ['locked_through' => '2026-03-31']]]);

        foreach (['2026-03-31', '2026-01-01'] as $day) {
            try {
                $this->ledger()->post($this->cashSale('1.00', $day));
                $this->fail("{$day} is locked");
            } catch (LedgerLockedException $e) {
                $this->assertStringContainsString('locked through 2026-03-31', $e->getMessage());
            }
        }

        $this->ledger()->post($this->cashSale('1.00', '2026-04-01'));
        $this->assertSame('2026-03-31', $this->ledger()->lockedThrough());
        $this->assertSame(1, DB::table('journals')->count());
    }

    public function test_a_branch_is_bound_by_its_business_lock_date(): void
    {
        $branch = $this->createBranch($this->shop);
        $this->shop->update(['settings' => ['ledger' => ['locked_through' => '2026-03-31']]]);
        $this->actAs($branch);

        $this->expectException(LedgerLockedException::class);
        $this->ledger()->post($this->cashSale('1.00', '2026-03-15')->withBranch($branch->id));
    }

    public function test_an_invalid_lock_date_setting_refuses_posting(): void
    {
        $this->shop->update(['settings' => ['ledger' => ['locked_through' => '31/03/2026']]]);

        $this->expectException(LedgerLockedException::class);
        $this->expectExceptionMessage('not a valid');
        $this->ledger()->post($this->cashSale('1.00', '2027-01-01'));
    }

    // ------------------------------------------------------------------ accounts, branches, tenants

    public function test_an_account_of_another_business_is_refused_in_both_directions(): void
    {
        $cashA = $this->acc(T::CASH_IN_HAND);
        $salesA = $this->acc(T::SALES_GOLD_JEWELLERY);

        [$b] = $this->business();
        $cashB = $this->acc(T::CASH_IN_HAND);

        try {
            $this->ledger()->post(JournalDraft::on($this->day('2026-03-01'))->debit($cashA, '1')->credit($this->acc(T::SALES_GOLD_JEWELLERY), '1'));
            $this->fail('B must not post to A\'s account');
        } catch (UnknownAccountException $e) {
            $this->assertStringContainsString('does not exist in this business', $e->getMessage());
        }

        $this->actAs($this->shop);
        $this->expectException(UnknownAccountException::class);
        try {
            $this->ledger()->post(JournalDraft::on($this->day('2026-03-01'))->debit($cashB, '1')->credit($salesA, '1'));
        } finally {
            $this->assertSame(0, DB::table('journals')->count());
        }
    }

    public function test_a_branch_of_another_business_is_refused_and_journals_are_invisible_across_businesses(): void
    {
        $mine = $this->ledger()->post($this->cashSale('5.00'));

        [$b] = $this->business();
        $branchB = $this->createBranch($b);

        $this->assertNull($this->ledger()->find((int) $mine->id), 'B cannot read A\'s journal by id');
        $this->assertSame([], iterator_to_array($this->ledger()->journals()));
        $this->assertSame(0, Journal::count(), 'the read model is business-scoped');

        $this->actAs($this->shop);
        try {
            $this->ledger()->post($this->cashSale('1.00')->withBranch($branchB->id));
            $this->fail('A cannot post into B\'s branch');
        } catch (InvalidBranchException) {
        }
        try {
            $this->ledger()->post($this->cashSale('1.00')->withBranch($b->id));
            $this->fail('A cannot post into B\'s main shop');
        } catch (InvalidBranchException) {
        }

        $this->assertSame(1, Journal::count());
        $this->assertSame(1, DB::table('journals')->count());
    }

    public function test_unknown_inactive_and_mismatched_accounts_are_refused(): void
    {
        $sales = $this->acc(T::SALES_GOLD_JEWELLERY);

        try {
            $ghost = new AccountRef(999999, '1010', 'Ghost', AccountType::Asset, Unit::Money);
            $this->ledger()->post(JournalDraft::on($this->day('2026-03-01'))->debit($ghost, '1')->credit($sales, '1'));
            $this->fail('unknown account');
        } catch (UnknownAccountException) {
        }

        $cash = Account::bySystemKey(T::CASH_IN_HAND);
        try {
            $asExpense = new AccountRef($cash->id, $cash->code, 'Cash', AccountType::Expense, Unit::Money);
            $this->ledger()->post(JournalDraft::on($this->day('2026-03-01'))->debit($asExpense, '1')->credit($sales, '1'));
            $this->fail('type mismatch');
        } catch (AccountMismatchException $e) {
            $this->assertStringContainsString('asset/money in the database', $e->getMessage());
        }

        $bank = Account::bySystemKey(T::BANK);
        $bank->update(['is_active' => false]);
        try {
            $this->ledger()->post(JournalDraft::on($this->day('2026-03-01'))->debit($bank->toRef(), '1')->credit($sales, '1'));
            $this->fail('inactive account');
        } catch (InactiveAccountException $e) {
            $this->assertStringContainsString('deactivated', $e->getMessage());
        }

        $this->assertSame(0, DB::table('journals')->count());
    }

    public function test_a_non_numeric_party_id_is_refused(): void
    {
        $this->expectException(InvalidPartyException::class);
        $this->ledger()->post(JournalDraft::on($this->day('2026-03-01'))
            ->debit($this->acc(T::ACCOUNTS_RECEIVABLE), '1', PartyRef::customer('C-17'))
            ->credit($this->acc(T::SALES_GOLD_JEWELLERY), '1'));
    }

    public function test_posting_without_a_tenant_is_refused(): void
    {
        $draft = $this->cashSale('1.00');
        Tenancy::set(null);

        $this->expectException(NoTenantException::class);
        $this->ledger()->post($draft);
    }

    // ------------------------------------------------------------------ read-only models

    public function test_ledger_models_refuse_every_eloquent_write(): void
    {
        $posted = $this->ledger()->post($this->lendTwoBhori(PartyRef::customer(3)));
        $journal = Journal::findOrFail($posted->id);

        $attempts = [
            'update journal' => fn () => $journal->forceFill(['memo' => 'changed'])->save(),
            'delete journal' => fn () => $journal->delete(),
            'create journal' => fn () => (new Journal)->forceFill(['shop_id' => $this->shop->id, 'number' => 9])->save(),
            'update gold line' => fn () => JournalGoldLine::firstOrFail()->forceFill(['fine_grams' => '1'])->save(),
            'delete gold line' => fn () => JournalGoldLine::firstOrFail()->delete(),
            'create money line' => fn () => (new JournalMoneyLine)->forceFill(['journal_id' => $posted->id])->save(),
        ];

        foreach ($attempts as $name => $attempt) {
            try {
                $attempt();
                $this->fail("{$name} must be refused");
            } catch (LogicException) {
            }
        }

        $this->assertSame('Gold lent', DB::table('journals')->value('memo'));
        $this->assertSame(2, DB::table('journal_gold_lines')->count());
    }
}
