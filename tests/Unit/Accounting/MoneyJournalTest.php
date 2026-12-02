<?php

namespace Tests\Unit\Accounting;

use App\Support\Accounting\InvalidJournalException;
use App\Support\Accounting\MoneyLine;
use App\Support\Accounting\PartyRef;
use App\Support\Accounting\Side;
use App\Support\Accounting\TrialBalance;
use App\Support\Accounting\UnbalancedJournalException;
use App\Support\Accounting\Unit;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The MONEY side of a journal: every way it can be wrong, and the ways it can be right.
 */
class MoneyJournalTest extends AccountingTestCase
{
    public function test_a_balanced_cash_sale_finalizes_and_its_totals_are_exact(): void
    {
        // debit  : 11,250.50
        // credits: 10,000.00 + 1,250.50 = 11,250.50
        $posted = $this->draft('2026-01-05')
            ->debit($this->cash, '11250.50')
            ->credit($this->sales, '10000.00')
            ->credit($this->vat, '1250.50')
            ->finalize();

        $this->assertDec('11250.5', $posted->totalDebit());
        $this->assertDec('11250.5', $posted->totalCredit());
        $this->assertCount(3, $posted->moneyLines);
        $this->assertTrue($posted->hasMoney());
        $this->assertFalse($posted->hasGold());
        $this->assertSame([Side::Debit, Side::Credit, Side::Credit], array_map(fn (MoneyLine $l) => $l->side, $posted->moneyLines));
    }

    public function test_one_paisa_too_many_on_the_debit_side_is_rejected_with_the_exact_difference(): void
    {
        // debit 1,000.01 vs credit 1,000.00 -> debits exceed credits by 0.01
        try {
            $this->draft('2026-01-05')->debit($this->cash, '1000.01')->credit($this->sales, '1000.00')->finalize();
            $this->fail('A journal that is off by 0.01 must not post.');
        } catch (UnbalancedJournalException $e) {
            $this->assertSame(Unit::Money, $e->unit);
            $this->assertDec('0.01', $e->difference());
            $this->assertDec('1000.01', $e->totalIn);
            $this->assertDec('1000', $e->totalOut);
            $this->assertStringContainsString('difference 0.01', $e->getMessage());
            $this->assertStringContainsString('debits exceed credits', $e->getMessage());
            $this->assertStringContainsString('total debits 1000.01', $e->getMessage());
            $this->assertStringContainsString('total credits 1000.00', $e->getMessage());
        }
    }

    public function test_one_paisa_too_many_on_the_credit_side_is_rejected_with_the_exact_difference(): void
    {
        // debit 1,000.00 vs credit 1,000.01 -> credits exceed debits by 0.01
        try {
            $this->draft('2026-01-05')->debit($this->cash, '1000.00')->credit($this->sales, '1000.01')->finalize();
            $this->fail('A journal that is off by 0.01 must not post.');
        } catch (UnbalancedJournalException $e) {
            $this->assertDec('-0.01', $e->difference(), 'difference() is debits minus credits');
            $this->assertStringContainsString('difference 0.01', $e->getMessage());
            $this->assertStringContainsString('credits exceed debits', $e->getMessage());
        }
    }

    public function test_the_unbalanced_exception_is_also_an_invalid_journal_exception(): void
    {
        $this->expectException(InvalidJournalException::class);
        $this->draft('2026-01-05')->debit($this->cash, '10')->credit($this->sales, '9.99')->finalize();
    }

    public function test_many_small_lines_balance_exactly_where_floats_would_not(): void
    {
        // ten debits of 0.10 = 1.00 exactly (in binary floats ten times 0.1 is 0.9999999999999999)
        $draft = $this->draft('2026-01-05');
        for ($i = 0; $i < 10; $i++) {
            $draft = $draft->debit($this->cash, '0.10');
        }
        $posted = $draft->credit($this->sales, '1.00')->finalize();
        $this->assertDec('1', $posted->totalDebit());

        // 0.10 + 0.20 = 0.30
        $posted = $this->draft('2026-01-05')->debit($this->cash, '0.10')->debit($this->bank, '0.20')->credit($this->sales, '0.30')->finalize();
        $this->assertDec('0.3', $posted->totalDebit());
    }

    public function test_debits_only_is_reported_as_unbalanced_by_the_whole_amount(): void
    {
        // debits 100 + 50 = 150, credits 0
        try {
            $this->draft('2026-01-05')->debit($this->cash, '100')->debit($this->bank, '50')->finalize();
            $this->fail('expected rejection');
        } catch (UnbalancedJournalException $e) {
            $this->assertDec('150', $e->difference());
            $this->assertStringContainsString('difference 150.00', $e->getMessage());
        }
    }

    // ------------------------------------------------------------------ line level

    public static function zeroAmounts(): array
    {
        return ['zero' => ['0'], 'zero with decimals' => ['0.00'], 'negative zero' => ['-0.0']];
    }

    #[DataProvider('zeroAmounts')]
    public function test_a_zero_amount_line_is_rejected(string $amount): void
    {
        $this->expectException(InvalidJournalException::class);
        $this->expectExceptionMessage('must be greater than zero');
        $this->draft('2026-01-05')->debit($this->cash, $amount);
    }

    public static function negativeAmounts(): array
    {
        return ['minus one' => ['-1.00'], 'minus a paisa' => ['-0.01'], 'large' => ['-250000']];
    }

    #[DataProvider('negativeAmounts')]
    public function test_a_negative_amount_is_rejected_on_either_side(string $amount): void
    {
        try {
            $this->draft('2026-01-05')->debit($this->cash, $amount);
            $this->fail('negative debit accepted');
        } catch (InvalidJournalException $e) {
            $this->assertStringContainsString('must be greater than zero', $e->getMessage());
        }

        $this->expectException(InvalidJournalException::class);
        $this->draft('2026-01-05')->credit($this->sales, $amount);
    }

    public function test_more_than_two_decimals_is_rejected_instead_of_silently_rounded(): void
    {
        // Two 0.004 debits and one 0.008 credit "balance" in exact arithmetic, but a DECIMAL(x,2) column
        // would store 0.00 + 0.00 against 0.01. Refusing to round implicitly keeps memory and database equal.
        try {
            $this->draft('2026-01-05')->debit($this->cash, '0.004');
            $this->fail('3-decimal amount accepted');
        } catch (InvalidJournalException $e) {
            $this->assertStringContainsString('3 decimal places', $e->getMessage());
            $this->assertStringContainsString('Round it explicitly', $e->getMessage());
        }

        // up to two decimals is fine; the amount is kept as its normalised exact value
        foreach (['10' => '10', '10.5' => '10.5', '10.50' => '10.5', '0.01' => '0.01'] as $input => $normalised) {
            $this->assertDec($normalised, $this->draft('2026-01-05')->debit($this->cash, (string) $input)->moneyLines[0]->amount);
        }
    }

    public function test_float_amounts_are_rejected_on_purpose(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Floats are not accepted');
        $this->draft('2026-01-05')->debit($this->cash, 10.5);
    }

    public function test_a_gold_account_cannot_be_used_on_a_money_line(): void
    {
        try {
            $this->draft('2026-01-05')->debit($this->custGoldDue, '100');
            $this->fail('gold account accepted on a money line');
        } catch (InvalidJournalException $e) {
            $this->assertStringContainsString('1110 Customer Gold Due', $e->getMessage());
            $this->assertStringContainsString('gold ledger', $e->getMessage());
            $this->assertStringContainsString('money line', $e->getMessage());
        }
    }

    public function test_a_line_has_one_side_so_a_two_column_row_with_both_is_rejected(): void
    {
        try {
            $this->draft('2026-01-05')->row($this->cash, '100', '50');
            $this->fail('row with debit AND credit accepted');
        } catch (InvalidJournalException $e) {
            $this->assertStringContainsString('cannot be both a debit and a credit', $e->getMessage());
            $this->assertStringContainsString('debit 100, credit 50', $e->getMessage());
        }
    }

    public function test_a_two_column_row_needs_exactly_one_positive_amount(): void
    {
        // both zero
        try {
            $this->draft('2026-01-05')->row($this->cash, '0', '0.00');
            $this->fail('empty row accepted');
        } catch (InvalidJournalException $e) {
            $this->assertStringContainsString('needs a debit or a credit amount', $e->getMessage());
        }

        // a negative column is not "the other side"
        foreach ([['-5', '0'], ['0', '-5'], ['10', '-5']] as [$debit, $credit]) {
            try {
                $this->draft('2026-01-05')->row($this->cash, $debit, $credit);
                $this->fail("row {$debit}/{$credit} accepted");
            } catch (InvalidJournalException) {
                $this->addToAssertionCount(1);
            }
        }

        // exactly one column: fine, and it picks the side
        $d = $this->draft('2026-01-05')->row($this->cash, '100.00', '0')->row($this->sales, '0', '100');
        $this->assertSame(Side::Debit, $d->moneyLines[0]->side);
        $this->assertSame(Side::Credit, $d->moneyLines[1]->side);
        $this->assertDec('100', $d->moneyLines[1]->amount);
        $this->assertDec('100', $d->finalize()->totalDebit());
    }

    // ------------------------------------------------------------------ whole journal

    public function test_an_empty_journal_is_rejected(): void
    {
        $this->expectException(InvalidJournalException::class);
        $this->expectExceptionMessage('at least one money line or one gold line');
        $this->draft('2026-01-05')->finalize();
    }

    public function test_a_single_money_line_is_rejected_as_too_few_lines(): void
    {
        try {
            $this->draft('2026-01-05')->debit($this->cash, '100')->finalize();
            $this->fail('a one-line journal cannot offset itself');
        } catch (InvalidJournalException $e) {
            $this->assertNotInstanceOf(UnbalancedJournalException::class, $e, 'reported as a structure problem, not as an imbalance');
            $this->assertStringContainsString('money journal needs at least two lines', $e->getMessage());
            $this->assertStringContainsString('got 1', $e->getMessage());
        }
    }

    public function test_the_same_account_may_sit_on_both_sides_when_the_party_differs(): void
    {
        // moving 500.00 of debt from customer 1 to customer 2: Dr AR[customer 2], Cr AR[customer 1]
        $posted = $this->draft('2026-01-05')
            ->debit($this->ar, '500.00', PartyRef::customer(2))
            ->credit($this->ar, '500.00', PartyRef::customer(1))
            ->finalize();

        $tb = TrialBalance::from([$posted]);
        $this->assertCount(1, $tb->rows);
        $this->assertDec('500', $tb->rows[0]->debit);
        $this->assertDec('500', $tb->rows[0]->credit);
        $this->assertDec('0', $tb->balanceOf($this->ar), 'the account nets to zero, each customer does not');
    }

    /** Lines are [side, amount, customer id or null], all on the cash account. */
    public static function washJournals(): array
    {
        return [
            'one account both sides, no party' => [[['debit', '100', null], ['credit', '100', null]]],
            'same party both sides' => [[['debit', '100', 1], ['credit', '100', 1]]],
            'split lines that cancel' => [[['debit', '50', null], ['debit', '50', null], ['credit', '100', null]]],
        ];
    }

    #[DataProvider('washJournals')]
    public function test_a_journal_whose_lines_cancel_out_completely_is_rejected(array $lines): void
    {
        // Typical cause: the debit and the credit account were both resolved to the same default account.
        // Documented decision: same account on both sides is allowed (see the party test above and the next one),
        // but a journal that records NOTHING is a mapping bug and is refused.
        $draft = $this->draft('2026-01-05');
        foreach ($lines as [$side, $amount, $customerId]) {
            $party = $customerId === null ? null : PartyRef::customer($customerId);
            $draft = $side === 'debit'
                ? $draft->debit($this->cash, $amount, $party)
                : $draft->credit($this->cash, $amount, $party);
        }

        $this->expectException(InvalidJournalException::class);
        $this->expectExceptionMessage('cancel out completely');
        $draft->finalize();
    }

    public function test_partially_offsetting_lines_on_one_account_are_allowed(): void
    {
        // Dr Cash 1,000.00 (tendered)   Cr Cash 50.00 (change)   Cr Sales 950.00
        // debits 1,000.00 = credits 50.00 + 950.00
        $posted = $this->draft('2026-01-05')
            ->debit($this->cash, '1000.00')
            ->credit($this->cash, '50.00')
            ->credit($this->sales, '950.00')
            ->finalize();

        $tb = TrialBalance::from([$posted]);
        $this->assertDec('1000', $tb->row($this->cash)->debit);
        $this->assertDec('50', $tb->row($this->cash)->credit);
        $this->assertDec('950', $tb->balanceOf($this->cash), 'cash is debit-normal: 1,000 - 50');
    }

    public function test_party_and_memo_stay_on_their_line_and_blank_memos_become_null(): void
    {
        $draft = $this->draft('2026-01-05')
            ->debit($this->ar, '100', PartyRef::customer(5), '  advance on order 9  ')
            ->credit($this->sales, '100', null, '   ');

        [$debit, $credit] = $draft->moneyLines;
        $this->assertSame('advance on order 9', $debit->memo);
        $this->assertSame('customer:5', $debit->party?->key());
        $this->assertNull($credit->memo);
        $this->assertNull($credit->party);
    }

    public function test_validate_is_pure_and_finalize_can_be_repeated(): void
    {
        $unbalanced = $this->draft('2026-01-05')->debit($this->cash, '100')->credit($this->sales, '99');

        for ($i = 0; $i < 2; $i++) {
            try {
                $unbalanced->validate();
                $this->fail('expected rejection');
            } catch (UnbalancedJournalException $e) {
                $this->assertDec('1', $e->difference());
            }
        }
        $this->assertCount(2, $unbalanced->moneyLines, 'validate() never touches the draft');

        $fixed = $unbalanced->credit($this->vat, '1');
        $fixed->validate();
        $first = $fixed->finalize();
        $second = $fixed->finalize();
        $this->assertSame($first->toArray(), $second->toArray());
    }

    public function test_the_running_totals_of_a_draft_show_how_far_it_is_from_balanced(): void
    {
        $draft = $this->draft('2026-01-05')->debit($this->cash, '700.25')->credit($this->sales, '500.00');

        // 700.25 - 500.00 = 200.25 still to be credited
        $this->assertDec('700.25', $draft->totalDebit());
        $this->assertDec('500', $draft->totalCredit());
        $this->assertDec('200.25', $draft->totalDebit()->sub($draft->totalCredit()));
    }
}
