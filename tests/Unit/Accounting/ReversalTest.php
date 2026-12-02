<?php

namespace Tests\Unit\Accounting;

use App\Support\Accounting\Direction;
use App\Support\Accounting\GoldBalances;
use App\Support\Accounting\GoldLine;
use App\Support\Accounting\InvalidJournalException;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\MoneyLine;
use App\Support\Accounting\PartyRef;
use App\Support\Accounting\PostedJournal;
use App\Support\Accounting\Side;
use App\Support\Accounting\TrialBalance;

/**
 * Completed records are never edited: corrections are REVERSING entries.
 */
class ReversalTest extends AccountingTestCase
{
    /** Dr Cash 11,250.50 / Cr Sales 10,000.00 / Cr VAT 1,250.50 - branch 3, invoice 123, key 'invoice:123:post'. */
    private function original(): PostedJournal
    {
        return JournalDraft::on($this->at('2026-02-10', '15:00:00'), 'Cash sale #123')
            ->withSource('invoice', 123)
            ->withIdempotencyKey('invoice:123:post')
            ->withBranch(3)
            ->debit($this->cash, '11250.50')
            ->credit($this->sales, '10000.00')
            ->credit($this->vat, '1250.50')
            ->finalize();
    }

    /** Customer 7 hands over 12 g of 22K old gold (11 g fine) worth 99,000.00 against his invoice. */
    private function exchange(): PostedJournal
    {
        $customer = PartyRef::customer(7);

        return $this->draft('2026-02-10', 'old gold exchange')
            ->goldIn($this->oldGold, '22K', '12', '11')
            ->goldOut($this->custGoldDeposit, '22K', '12', '11', $customer)
            ->debit($this->inventory, '99000.00')
            ->credit($this->ar, '99000.00', $customer)
            ->finalize();
    }

    public function test_a_reversal_puts_every_money_line_on_the_opposite_side_and_links_the_original(): void
    {
        $original = $this->original();
        $reversal = $original->reverse($this->at('2026-02-11'), 'Invoice #123 cancelled')->finalize();

        $this->assertSame(
            [[Side::Credit, '1010', '11250.5'], [Side::Debit, '4010', '10000'], [Side::Debit, '2040', '1250.5']],
            array_map(fn (MoneyLine $l) => [$l->side, $l->account->code, $l->amount->toString()], $reversal->moneyLines),
        );
        $this->assertSame($original, $reversal->reversalOf);
        $this->assertTrue($reversal->isReversal());
        $this->assertSame('Invoice #123 cancelled', $reversal->memo);
        $this->assertSame('2026-02-11', $reversal->accountingDate());
        $this->assertSame(3, $reversal->branchId, 'the correction belongs to the same branch books');
        $this->assertSame('invoice', $reversal->sourceType);
        $this->assertSame(123, $reversal->sourceId);
        $this->assertNull($reversal->idempotencyKey, 'a reversal needs its own key; the original key must not be reused');
        $this->assertSame([], $reversal->goldLines);
    }

    public function test_original_plus_reversal_nets_to_exactly_zero_on_every_money_account(): void
    {
        $original = $this->original();
        $reversal = $original->reverse($this->at('2026-02-11'), 'cancelled')->finalize();

        $tb = TrialBalance::from([$original, $reversal]);

        // each account: one side gets the original amount, the other side the reversal
        $this->assertCount(3, $tb->rows);
        foreach ([[$this->cash, '11250.5'], [$this->sales, '10000'], [$this->vat, '1250.5']] as [$account, $amount]) {
            $row = $tb->row($account);
            $this->assertDec($amount, $row->debit, $account->label());
            $this->assertDec($amount, $row->credit, $account->label());
            $this->assertDec('0', $row->balance(), $account->label());
        }
        // total debit = 11,250.50 (original) + 10,000.00 + 1,250.50 (reversal) = 22,501.00
        $this->assertDec('22501', $tb->totalDebit());
        $this->assertDec('22501', $tb->totalCredit());
        $this->assertTrue($tb->isBalanced());
    }

    public function test_a_gold_reversal_flips_every_direction_and_nets_to_zero_on_every_account_party_and_purity(): void
    {
        $original = $this->lendGold('2026-02-01', self::TWO_BHORI, self::TWO_BHORI_FINE_22K);
        $reversal = $original->reverse($this->at('2026-02-02'), 'lent by mistake')->finalize();

        $this->assertSame([Direction::Out, Direction::In], array_map(fn (GoldLine $l) => $l->direction, $reversal->goldLines));
        $this->assertSame(['1110', '1200'], array_map(fn (GoldLine $l) => $l->account->code, $reversal->goldLines));

        $journals = [$original, $reversal];
        $byAccount = GoldBalances::byAccount($journals);
        $this->assertCount(2, $byAccount);
        foreach ($byAccount as $row) {
            $this->assertDec('23.328', $row->inWeight);
            $this->assertDec('23.328', $row->outWeight);
            $this->assertDec('21.384', $row->inFine);
            $this->assertDec('21.384', $row->outFine);
            $this->assertTrue($row->isZero(), $row->account->label());
        }
        foreach ([...GoldBalances::byParty($journals), ...GoldBalances::byPurity($journals)] as $row) {
            $this->assertTrue($row->isZero(), $row->key);
        }
    }

    public function test_a_mixed_money_and_gold_journal_reverses_on_both_ledgers(): void
    {
        $original = $this->exchange();
        $reversal = $original->reverse($this->at('2026-02-11'), 'exchange cancelled')->finalize();

        $this->assertTrue($reversal->hasMoney() && $reversal->hasGold());

        $tb = TrialBalance::from([$original, $reversal]);
        $this->assertCount(2, $tb->rows);
        foreach ($tb->rows as $row) {
            $this->assertTrue($row->balance()->isZero(), $row->account->label());
        }
        $this->assertDec('198000', $tb->totalDebit(), '99,000.00 original + 99,000.00 reversal');

        // each gold account saw 12 g (11 g fine) go one way in the original and the other way in the reversal
        $goldRows = GoldBalances::byAccount([$original, $reversal]);
        $this->assertCount(2, $goldRows);
        foreach ($goldRows as $row) {
            $this->assertTrue($row->isZero(), $row->account->label());
            $this->assertDec('12', $row->inWeight);
            $this->assertDec('12', $row->outWeight);
            $this->assertDec('11', $row->inFine);
            $this->assertDec('11', $row->outFine);
        }
    }

    public function test_reversing_a_reversal_recreates_the_original_effect(): void
    {
        $original = $this->original();
        $first = $original->reverse($this->at('2026-02-11'), 'cancelled')->finalize();
        $second = $first->reverse($this->at('2026-02-12'), 'cancellation withdrawn')->finalize();

        $this->assertSame($first, $second->reversalOf);
        $this->assertSame($original, $second->reversalOf->reversalOf);

        // the second reversal is, line for line, the original again
        $this->assertSame(
            array_map(fn (MoneyLine $l) => $l->signature(), $original->moneyLines),
            array_map(fn (MoneyLine $l) => $l->signature(), $second->moneyLines),
        );

        // cash: debits 11,250.50 + 11,250.50, credits 11,250.50 -> 11,250.50 ; sales: credits 2 x 10,000, debit 10,000 -> 10,000 ;
        // vat: credits 2 x 1,250.50, debit 1,250.50 -> 1,250.50
        $tb = TrialBalance::from([$original, $first, $second]);
        $this->assertDec('11250.5', $tb->balanceOf($this->cash));
        $this->assertDec('10000', $tb->balanceOf($this->sales));
        $this->assertDec('1250.5', $tb->balanceOf($this->vat));
        // three journals of 11,250.50 each
        $this->assertDec('33751.5', $tb->totalDebit());
        $this->assertTrue($tb->isBalanced());
    }

    public function test_reversing_a_gold_reversal_recreates_the_original_gold_position(): void
    {
        $original = $this->lendGold('2026-02-01', self::TWO_BHORI, self::TWO_BHORI_FINE_22K);
        $first = $original->reverse($this->at('2026-02-02'), 'lent by mistake')->finalize();
        $second = $first->reverse($this->at('2026-02-03'), 'it was right after all')->finalize();

        $rows = GoldBalances::byAccount([$original, $first, $second]);
        $this->assertSame(['1110', '1200'], array_map(fn ($r) => $r->account->code, $rows));
        $this->assertDec('23.328', $rows[0]->netWeight(), 'customer owes 2 bhori again');
        $this->assertDec('21.384', $rows[0]->netFine());
        $this->assertDec('-23.328', $rows[1]->netWeight());
        $this->assertDec('-21.384', $rows[1]->netFine());
    }

    public function test_reversing_never_touches_the_original(): void
    {
        $original = $this->original();
        $before = $original->toArray();

        $draft = $original->reverse($this->at('2026-02-11'), 'cancelled');
        $reversal = $draft->finalize();

        $this->assertSame($before, $original->toArray());
        $this->assertSame(Side::Debit, $original->moneyLines[0]->side);
        $this->assertSame(Side::Credit, $reversal->moneyLines[0]->side);
        $this->assertNull($original->reversalOf);
    }

    public function test_the_reversal_keeps_party_memo_purity_and_weights_of_every_line(): void
    {
        $customer = PartyRef::customer(7);
        $original = $this->draft('2026-02-10')
            ->debit($this->ar, '500.00', $customer, 'order 9')
            ->credit($this->sales, '500.00')
            ->goldIn($this->custGoldDue, '22K', self::HALF_BHORI, self::HALF_BHORI_FINE_22K, $customer, 'half bhori')
            ->goldOut($this->goldStock, '22K', self::HALF_BHORI, self::HALF_BHORI_FINE_22K)
            ->finalize();

        $reversal = $original->reverse($this->at('2026-02-10'), 'undo')->finalize();

        $this->assertSame('customer:7', $reversal->moneyLines[0]->party?->key());
        $this->assertSame('order 9', $reversal->moneyLines[0]->memo);
        $this->assertSame(Side::Credit, $reversal->moneyLines[0]->side);

        $line = $reversal->goldLines[0];
        $this->assertSame(Direction::Out, $line->direction);
        $this->assertSame('customer:7', $line->party?->key());
        $this->assertSame('half bhori', $line->memo);
        $this->assertSame('22K', $line->purity);
        $this->assertDec('5.832', $line->weightGrams);
        $this->assertDec('5.346', $line->fineGrams);
    }

    public function test_a_reversal_of_a_persisted_journal_points_at_its_id(): void
    {
        $stored = $this->original()->withId(10);
        $reversal = $stored->reverse($this->at('2026-02-11'), 'cancelled')->finalize();

        $this->assertSame(10, $reversal->reversalOfId());
        $this->assertSame(10, $reversal->toArray()['reversal_of_id']);
        $this->assertTrue($reversal->toArray()['is_reversal']);
    }

    public function test_a_reversal_gets_its_own_idempotency_key_when_asked(): void
    {
        $original = $this->original();
        $reversal = $original->reverse($this->at('2026-02-11'), 'cancelled')
            ->withIdempotencyKey('invoice:123:reverse')
            ->finalize();

        $this->assertSame('invoice:123:reverse', $reversal->idempotencyKey);
        $this->assertSame('invoice:123:post', $original->idempotencyKey);
    }

    // ------------------------------------------------------------------ guard rails

    public function test_a_reversal_needs_a_reason(): void
    {
        foreach (['', '   '] as $memo) {
            try {
                $this->original()->reverse($this->at('2026-02-11'), $memo);
                $this->fail('a reversal without a reason was accepted');
            } catch (InvalidJournalException $e) {
                $this->assertStringContainsString('needs a memo', $e->getMessage());
            }
        }
    }

    public function test_a_reversal_cannot_be_dated_before_the_journal_it_reverses(): void
    {
        $original = $this->original(); // 2026-02-10 15:00

        try {
            $original->reverse($this->at('2026-02-09', '23:59:59'), 'too early');
            $this->fail('a reversal dated before the original was accepted');
        } catch (InvalidJournalException $e) {
            $this->assertStringContainsString('cannot precede', $e->getMessage());
            $this->assertStringContainsString('2026-02-09', $e->getMessage());
            $this->assertStringContainsString('2026-02-10', $e->getMessage());
        }

        // the same calendar day is fine, even at an earlier time of day
        $sameDay = $original->reverse($this->at('2026-02-10', '09:00:00'), 'same day')->finalize();
        $this->assertSame('2026-02-10', $sameDay->accountingDate());
    }

    public function test_a_reversal_draft_must_stay_an_exact_mirror(): void
    {
        $original = $this->original();
        $draft = $original->reverse($this->at('2026-02-11'), 'cancelled');

        // an extra (balanced) pair of lines
        try {
            $draft->debit($this->cash, '1.00')->credit($this->sales, '1.00')->finalize();
            $this->fail('extra lines accepted on a reversal');
        } catch (InvalidJournalException $e) {
            $this->assertStringContainsString('must mirror the journal it reverses exactly', $e->getMessage());
        }

        // lines copied WITHOUT swapping sides are not a reversal
        try {
            JournalDraft::on($this->at('2026-02-11'), 'wrong way round')
                ->withReversalOf($original)->withBranch(3)
                ->debit($this->cash, '11250.50')->credit($this->sales, '10000.00')->credit($this->vat, '1250.50')
                ->finalize();
            $this->fail('un-mirrored lines accepted on a reversal');
        } catch (InvalidJournalException $e) {
            $this->assertStringContainsString('must mirror', $e->getMessage());
        }

        // right sides, wrong amount
        try {
            JournalDraft::on($this->at('2026-02-11'), 'short')
                ->withReversalOf($original)->withBranch(3)
                ->credit($this->cash, '11250.00')->debit($this->sales, '10000.00')->debit($this->vat, '1250.00')
                ->finalize();
            $this->fail('a reversal for the wrong amount was accepted');
        } catch (InvalidJournalException $e) {
            $this->assertStringContainsString('must mirror', $e->getMessage());
        }
    }

    public function test_a_reversal_cannot_move_to_another_branch_or_back_in_time(): void
    {
        $draft = $this->original()->reverse($this->at('2026-02-11'), 'cancelled');

        foreach ([4, null] as $branch) {
            try {
                $draft->withBranch($branch)->finalize();
                $this->fail('a reversal in another branch was accepted');
            } catch (InvalidJournalException $e) {
                $this->assertStringContainsString('same branch', $e->getMessage());
            }
        }

        try {
            $draft->withDate($this->at('2026-02-09'))->finalize();
            $this->fail('a reversal dated before the original was accepted');
        } catch (InvalidJournalException $e) {
            $this->assertStringContainsString('cannot precede', $e->getMessage());
        }
    }

    public function test_a_hand_built_mirror_is_accepted_whatever_the_line_order(): void
    {
        $original = $this->original();

        $posted = JournalDraft::on($this->at('2026-02-11'), 'hand-made reversal')
            ->withReversalOf($original)->withBranch(3)
            ->debit($this->vat, '1250.50')->credit($this->cash, '11250.50')->debit($this->sales, '10000.00')
            ->finalize();

        $this->assertSame($original, $posted->reversalOf);
        $this->assertDec('11250.5', $posted->totalDebit());
    }

    public function test_a_journal_without_branch_or_source_reverses_without_them(): void
    {
        $original = $this->cashSale('2026-02-10', '500.00');
        $reversal = $original->reverse($this->at('2026-02-10'), 'oops')->finalize();

        $this->assertNull($reversal->branchId);
        $this->assertNull($reversal->sourceType);
        $this->assertNull($reversal->sourceId);
    }
}
