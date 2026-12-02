<?php

namespace Tests\Feature\Ledger;

use App\Models\Account;
use App\Models\ActivityLog;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\InvalidJournalException;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\PartyRef;
use App\Support\Ledger\Exceptions\AlreadyReversedException;
use App\Support\Ledger\Exceptions\JournalNotFoundException;
use App\Support\Ledger\Exceptions\LedgerLockedException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Reversals: mirrored lines, once only (service AND unique index), reversal-of-reversal, date/branch rules. */
class ReversalTest extends LedgerTestCase
{
    public function test_a_reversal_stores_the_exact_mirror_and_links_back(): void
    {
        $customer = PartyRef::customer(5);
        $original = $this->ledger()->post($this->lendTwoBhori($customer)
            ->debit($this->acc(T::ACCOUNTS_RECEIVABLE), '700.25', $customer, 'making')
            ->credit($this->acc(T::MAKING_CHARGE_INCOME), '700.25'));

        $reversal = $this->ledger()->reverse((int) $original->id, $this->day('2026-03-02'), 'Entered by mistake', $this->owner->id);

        $stored = $this->ledger()->find((int) $reversal->id);
        $this->assertTrue($stored->isReversal());
        $this->assertSame((string) $original->id, (string) $stored->reversalOfId());
        $this->assertSame('Entered by mistake', $stored->memo);

        $sides = DB::table('journal_money_lines')->where('journal_id', $reversal->id)->orderBy('id')->get(['side', 'amount', 'party_id', 'memo']);
        $this->assertSame(['C', 'D'], $sides->pluck('side')->all());
        $this->assertSame('making', $sides[0]->memo);
        $this->assertSame(['out', 'in'], DB::table('journal_gold_lines')->where('journal_id', $reversal->id)->orderBy('id')->pluck('direction')->all());

        $balances = $this->ledger()->partyBalances($customer);
        $this->assertSame('0', $balances->moneyBalance($this->acc(T::ACCOUNTS_RECEIVABLE))->toString());
        $this->assertSame('0', $balances->goldFine($this->acc(T::CUSTOMER_GOLD_DUE))->toString());

        $log = ActivityLog::withoutGlobalScopes()->where('action', 'ledger.reverse')->sole();
        $this->assertTrue($log->sensitive);
        $this->assertSame(1, $log->meta['reversal_of_number']);
        $this->assertSame(2, $log->meta['number']);
    }

    public function test_a_journal_can_be_reversed_only_once(): void
    {
        $original = $this->ledger()->post($this->cashSale('100.00'));
        $this->ledger()->reverse($original, $this->day('2026-03-02'), 'wrong amount');

        try {
            $this->ledger()->reverse($original, $this->day('2026-03-03'), 'again');
            $this->fail('second reversal must be refused');
        } catch (AlreadyReversedException $e) {
            $this->assertSame('Journal #1 has already been reversed by journal #2; a journal can be reversed only once. To restore its effect, reverse the reversal.', $e->getMessage());
        }

        // the same through post() with a reversal draft built by hand
        try {
            $this->ledger()->post($original->reverse($this->day('2026-03-03'), 'again'));
            $this->fail('second reversal through post() must be refused');
        } catch (AlreadyReversedException) {
        }

        $this->assertSame(2, DB::table('journals')->count());
        $this->assertSame(2, (int) DB::table('journal_counters')->value('last_number'));
    }

    public function test_the_database_itself_refuses_a_second_reversal(): void
    {
        $original = $this->ledger()->post($this->cashSale('100.00'));
        $this->ledger()->reverse($original, $this->day('2026-03-02'), 'x');

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('journals')->insert([
            'shop_id' => $this->shop->id, 'number' => 99, 'accounting_date' => '2026-03-02', 'posted_at' => now(),
            'memo' => 'raw', 'reversal_of_id' => $original->id,
        ]);
    }

    public function test_a_concurrent_second_reversal_is_caught_by_the_unique_index(): void
    {
        $original = $this->ledger()->post($this->cashSale('100.00'));
        $this->ledger()->reverse($original, $this->day('2026-03-02'), 'first');

        // the other request's reversal was not visible when this one checked
        $racing = new class extends \App\Support\Ledger\LedgerService
        {
            protected function isReversed(int $journalId): bool
            {
                return false;
            }
        };

        try {
            $racing->reverse($original, $this->day('2026-03-02'), 'second');
            $this->fail('the unique index must stop the second reversal');
        } catch (AlreadyReversedException $e) {
            $this->assertStringContainsString('already been reversed by journal #2', $e->getMessage());
            $this->assertInstanceOf(UniqueConstraintViolationException::class, $e->getPrevious());
        }
        $this->assertSame(2, (int) DB::table('journal_counters')->value('last_number'), 'the losing reversal released its number');
    }

    public function test_reversing_a_reversal_restores_the_original_effect(): void
    {
        $customer = PartyRef::customer(9);
        $original = $this->ledger()->post($this->lendTwoBhori($customer));
        $reversal = $this->ledger()->reverse($original, $this->day('2026-03-02'), 'cancel');
        $again = $this->ledger()->reverse($reversal, $this->day('2026-03-03'), 'cancellation was wrong');

        $this->assertSame((string) $reversal->id, (string) $this->ledger()->find((int) $again->id)->reversalOfId());
        $this->assertSame(self::TWO_BHORI, $this->ledger()->partyBalances($customer)->goldWeight($this->acc(T::CUSTOMER_GOLD_DUE), '22K')->toString());
        $this->assertSame(['in', 'out'], DB::table('journal_gold_lines')->where('journal_id', $again->id)->orderBy('id')->pluck('direction')->all());
    }

    public function test_a_reversal_cannot_precede_the_original_or_change_branch(): void
    {
        $branch = $this->createBranch($this->shop);
        $other = $this->createBranch($this->shop);
        $original = $this->ledger()->post($this->cashSale('100.00', '2026-03-10')->withBranch($branch->id));

        try {
            $this->ledger()->reverse($original, $this->day('2026-03-09'), 'too early');
            $this->fail('a reversal dated before the original must be refused');
        } catch (InvalidJournalException $e) {
            $this->assertStringContainsString('cannot precede', $e->getMessage());
        }

        try {
            $this->ledger()->post($original->reverse($this->day('2026-03-11'), 'moved')->withBranch($other->id));
            $this->fail('a reversal in another branch must be refused');
        } catch (InvalidJournalException $e) {
            $this->assertStringContainsString('same branch', $e->getMessage());
        }

        $this->assertSame(1, DB::table('journals')->count());
    }

    public function test_a_reversal_is_checked_against_the_stored_original_not_the_callers_copy(): void
    {
        $stored = $this->ledger()->post($this->cashSale('100.00'));

        // a PostedJournal claiming the stored id but with different lines (e.g. stale or forged in memory)
        $forged = JournalDraft::on($this->day('2026-03-01'), 'forged')
            ->debit($this->acc(T::CASH_IN_HAND), '999.00')
            ->credit($this->acc(T::SALES_GOLD_JEWELLERY), '999.00')
            ->finalize()->withId((int) $stored->id);

        try {
            $this->ledger()->post($forged->reverse($this->day('2026-03-02'), 'reverse the forged copy'));
            $this->fail('the mirror must be checked against the database');
        } catch (InvalidJournalException $e) {
            $this->assertStringContainsString('mirror', $e->getMessage());
        }
        $this->assertSame(1, DB::table('journals')->count());
    }

    public function test_a_reversal_may_post_to_an_account_deactivated_since_the_original(): void
    {
        $original = $this->ledger()->post(JournalDraft::on($this->day('2026-03-01'), 'deposit')
            ->debit($this->acc(T::BKASH), '50.00')->credit($this->acc(T::SALES_GOLD_JEWELLERY), '50.00'));
        Account::bySystemKey(T::BKASH)->update(['is_active' => false]);

        $reversal = $this->ledger()->reverse($original, $this->day('2026-03-02'), 'undo');
        $this->assertNotNull($reversal->id);
    }

    public function test_reversal_respects_the_lock_date_and_unknown_ids(): void
    {
        $original = $this->ledger()->post($this->cashSale('100.00', '2026-03-01'));
        $this->shop->update(['settings' => ['ledger' => ['locked_through' => '2026-03-31']]]);

        try {
            $this->ledger()->reverse($original, $this->day('2026-03-15'), 'inside the locked period');
            $this->fail('locked');
        } catch (LedgerLockedException) {
        }
        $this->assertNotNull($this->ledger()->reverse($original, $this->day('2026-04-01'), 'after the lock')->id);

        $this->expectException(JournalNotFoundException::class);
        $this->ledger()->reverse(424242, $this->day('2026-04-02'), 'nothing');
    }

    public function test_a_journal_of_another_business_cannot_be_reversed(): void
    {
        $original = $this->ledger()->post($this->cashSale('100.00'));
        $this->business();

        $this->expectException(JournalNotFoundException::class);
        $this->ledger()->reverse((int) $original->id, $this->day('2026-03-02'), 'not mine');
    }
}
