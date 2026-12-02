<?php

namespace Tests\Unit\Accounting;

use App\Support\Accounting\AccountRef;
use App\Support\Accounting\BalanceSheet;
use App\Support\Accounting\GoldBalances;
use App\Support\Accounting\IncomeStatement;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\MoneyLine;
use App\Support\Accounting\PartyRef;
use App\Support\Accounting\PartyType;
use App\Support\Accounting\PostedJournal;
use App\Support\Accounting\TrialBalance;
use App\Support\Accounting\UnbalancedJournalException;
use App\Support\Accounting\Unit;
use App\Support\Math\Decimal;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Invariants over seeded-random books. mt_srand() is fixed, so every run is identical.
 *
 * The generator builds money journals by drawing random debit and credit lines and closing the gap with
 * one more line, and gold journals the same way on fine weight (weights are multiples of 0.008 g so that
 * 24K/21K/18K fine weights are exact: x 1, x 0.875 = 7/8, x 0.75 = 3/4 - the gold analogue of "to the paisa").
 * What the generator creates is accumulated separately here, so the expected totals do not come from the
 * code under test.
 */
class RandomizedInvariantsTest extends AccountingTestCase
{
    /** @var list<AccountRef> */
    private array $moneyPool;

    /** @var list<AccountRef> */
    private array $goldPool;

    private Decimal $generatedMoney;

    private Decimal $generatedFine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->moneyPool = [
            $this->cash, $this->bank, $this->ar, $this->inventory, $this->ap, $this->vat, $this->advances,
            $this->capital, $this->drawings, $this->sales, $this->making, $this->cogs, $this->rent, $this->discounts,
        ];
        $this->goldPool = [$this->goldStock, $this->oldGold, $this->custGoldDue, $this->custGoldDeposit, $this->karigarGold, $this->wastage];
        $this->generatedMoney = Decimal::zero();
        $this->generatedFine = Decimal::zero();
    }

    // ------------------------------------------------------------------ generator

    private function pick(array $items): mixed
    {
        return $items[mt_rand(0, count($items) - 1)];
    }

    /** "x.yy" with x in 1..99999 - never zero, never more than 2 decimals, built from digits (no arithmetic). */
    private function randomAmount(): string
    {
        return mt_rand(1, 99999).'.'.str_pad((string) mt_rand(0, 99), 2, '0', STR_PAD_LEFT);
    }

    private function randomParty(): ?PartyRef
    {
        return mt_rand(0, 1) === 0 ? null : new PartyRef($this->pick(PartyType::cases()), mt_rand(1, 20));
    }

    private function randomMemo(): ?string
    {
        return mt_rand(0, 3) === 0 ? 'memo '.mt_rand(1, 99) : null;
    }

    /** @return array{0: string, 1: string} net weight, fine weight - exact, at most 5 decimals */
    private function randomGoldAmounts(): array
    {
        if (mt_rand(0, 4) === 0) {
            $weight = Decimal::of(mt_rand(1, 99999))->mul('0.00001');   // 0.00001 g steps, 24K

            return [$weight->toString(), $weight->toString()];
        }

        $weight = Decimal::of(mt_rand(1, 5000))->mul('0.008');           // 0.008 g steps
        $ratio = $this->pick(['1', '0.875', '0.75']);

        return [$weight->toString(), $weight->mul($ratio)->toString()];
    }

    private function purityFor(string $weight, string $fine): string
    {
        return match (Decimal::of($fine)->div($weight, 3)->toString()) {
            '0.875' => '21K',
            '0.75' => '18K',
            default => '24K',
        };
    }

    private function addRandomMoney(JournalDraft $draft): JournalDraft
    {
        $first = $this->pick($this->moneyPool);
        $others = array_values(array_filter($this->moneyPool, fn (AccountRef $a) => ! $a->equals($first)));
        $debits = Decimal::zero();
        $credits = Decimal::zero();

        for ($i = mt_rand(1, 3); $i > 0; $i--) {
            $amount = $this->randomAmount();
            $draft = $draft->debit($debits->isZero() ? $first : $this->pick($this->moneyPool), $amount, $this->randomParty(), $this->randomMemo());
            $debits = $debits->add($amount);
        }
        for ($i = mt_rand(1, 3); $i > 0; $i--) {
            $amount = $this->randomAmount();
            $draft = $draft->credit($this->pick($others), $amount, $this->randomParty(), $this->randomMemo());
            $credits = $credits->add($amount);
        }

        $gap = $debits->sub($credits);
        if ($gap->isPositive()) {
            $draft = $draft->credit($this->pick($others), $gap);
            $credits = $credits->add($gap);
        } elseif ($gap->isNegative()) {
            $draft = $draft->debit($this->pick($this->moneyPool), $gap->abs());
            $debits = $debits->add($gap->abs());
        }

        $this->generatedMoney = $this->generatedMoney->add($debits);

        return $draft;
    }

    private function addRandomGold(JournalDraft $draft): JournalDraft
    {
        $first = $this->pick($this->goldPool);
        $others = array_values(array_filter($this->goldPool, fn (AccountRef $a) => ! $a->equals($first)));
        $firstIn = mt_rand(0, 1) === 1;

        $fineA = Decimal::zero();   // the side that uses $first
        $fineB = Decimal::zero();   // the opposite side, never touches $first
        $add = function (JournalDraft $d, bool $in, AccountRef $account, string $weight, string $fine) {
            $purity = $this->purityFor($weight, $fine);

            return $in
                ? $d->goldIn($account, $purity, $weight, $fine, $this->randomParty(), $this->randomMemo())
                : $d->goldOut($account, $purity, $weight, $fine, $this->randomParty(), $this->randomMemo());
        };

        for ($i = mt_rand(1, 2); $i > 0; $i--) {
            [$weight, $fine] = $this->randomGoldAmounts();
            $draft = $add($draft, $firstIn, $fineA->isZero() ? $first : $this->pick($this->goldPool), $weight, $fine);
            $fineA = $fineA->add($fine);
        }
        for ($i = mt_rand(1, 2); $i > 0; $i--) {
            [$weight, $fine] = $this->randomGoldAmounts();
            $draft = $add($draft, ! $firstIn, $this->pick($others), $weight, $fine);
            $fineB = $fineB->add($fine);
        }

        // close the gap with one pure (24K) line, whose net weight equals its fine weight
        if ($fineA->gt($fineB)) {
            $gap = $fineA->sub($fineB);
            $draft = $add($draft, ! $firstIn, $this->pick($others), $gap->toString(), $gap->toString());
            $fineB = $fineB->add($gap);
        } elseif ($fineB->gt($fineA)) {
            $gap = $fineB->sub($fineA);
            $draft = $add($draft, $firstIn, $this->pick($this->goldPool), $gap->toString(), $gap->toString());
            $fineA = $fineA->add($gap);
        }

        $this->generatedFine = $this->generatedFine->add($fineA);

        return $draft;
    }

    /** @return list<JournalDraft> */
    private function randomDrafts(int $count): array
    {
        $base = $this->at('2026-01-01');
        $drafts = [];
        for ($n = 0; $n < $count; $n++) {
            $date = $base->modify('+'.mt_rand(0, 89).' days');
            $draft = JournalDraft::on($date, "random journal {$n}")->withBranch($this->pick([null, 1, 2, 3]));

            $kind = mt_rand(1, 3); // 1 money, 2 gold, 3 both
            if ($kind !== 2) {
                $draft = $this->addRandomMoney($draft);
            }
            if ($kind !== 1) {
                $draft = $this->addRandomGold($draft);
            }
            $drafts[] = $draft;
        }

        return $drafts;
    }

    /** @return list<PostedJournal> */
    private function randomJournals(int $count): array
    {
        return array_map(fn (JournalDraft $d) => $d->finalize(), $this->randomDrafts($count));
    }

    // ------------------------------------------------------------------ the invariants

    /** Debits = credits and fine in = fine out, per journal and over the whole book. */
    private function assertBooksBalance(array $journals): void
    {
        foreach ($journals as $journal) {
            $this->assertTrue($journal->totalDebit()->eq($journal->totalCredit()), 'money of one journal');
            $this->assertTrue($journal->totalFineIn()->eq($journal->totalFineOut()), 'gold of one journal');
        }

        $tb = TrialBalance::from($journals);
        $this->assertTrue($tb->isBalanced(), 'trial balance');
        $this->assertSame($this->generatedMoney->toString(), $tb->totalDebit()->toString(), 'total debits = what the generator created');
        $this->assertSame($this->generatedMoney->toString(), $tb->totalCredit()->toString());

        $sheet = BalanceSheet::from($tb);
        $this->assertTrue($sheet->isBalanced(), 'assets = liabilities + equity + net profit');
        $this->assertSame(
            IncomeStatement::from($tb)->netProfit()->toString(),
            $sheet->currentPeriodNetProfit->toString(),
            'income statement and balance sheet agree on the profit',
        );

        $netFine = Decimal::zero();
        $in = Decimal::zero();
        $out = Decimal::zero();
        foreach (GoldBalances::byAccount($journals) as $row) {
            $netFine = $netFine->add($row->netFine());
            $in = $in->add($row->inFine);
            $out = $out->add($row->outFine);
        }
        $this->assertSame('0', $netFine->toString(), 'fine gold is conserved');
        $this->assertSame($this->generatedFine->toString(), $in->toString(), 'fine in = what the generator created');
        $this->assertSame($this->generatedFine->toString(), $out->toString());
    }

    // ------------------------------------------------------------------ tests

    public function test_three_hundred_random_journals_balance_and_reverse_to_exactly_zero_on_every_account(): void
    {
        mt_srand(20261129);
        $journals = $this->randomJournals(300);
        $this->assertCount(300, $journals);
        $this->assertGreaterThan(0, count(array_filter($journals, fn ($j) => $j->hasMoney() && $j->hasGold())), 'the sample must contain journals with both ledgers');
        $this->assertGreaterThan(0, count(array_filter($journals, fn ($j) => $j->hasGold() && ! $j->hasMoney())));
        $this->assertGreaterThan(0, count(array_filter($journals, fn ($j) => $j->hasMoney() && ! $j->hasGold())));

        $this->assertBooksBalance($journals);

        // reverse every single journal
        $end = $this->at('2026-06-30');
        $reversals = array_map(fn (PostedJournal $j) => $j->reverse($end, 'reverse everything')->finalize(), $journals);
        $both = [...$journals, ...$reversals];

        $tb = TrialBalance::from($both);
        $this->assertTrue($tb->isBalanced());
        $this->assertNotSame([], $tb->rows);
        foreach ($tb->rows as $row) {
            $this->assertTrue($row->balance()->isZero(), "{$row->account->label()} must be exactly zero, is {$row->balance()}");
            $this->assertTrue($row->debit->eq($row->credit), $row->account->label());
        }
        foreach ($this->moneyPool as $account) {
            $this->assertSame('0', $tb->balanceOf($account)->toString(), $account->label());
        }
        // each side posted twice: the original and the mirror
        $this->assertSame($this->generatedMoney->mul(2)->toString(), $tb->totalDebit()->toString());

        $this->assertSame('0', IncomeStatement::from($tb)->netProfit()->toString());
        $this->assertTrue(BalanceSheet::from($tb)->isBalanced());

        foreach ([GoldBalances::byAccount($both), GoldBalances::byParty($both), GoldBalances::byPurity($both)] as $rows) {
            $this->assertNotSame([], $rows);
            foreach ($rows as $row) {
                $this->assertTrue($row->isZero(), "gold row {$row->key} must be exactly zero");
                $this->assertTrue($row->inWeight->eq($row->outWeight));
                $this->assertTrue($row->inFine->eq($row->outFine));
            }
        }
    }

    public static function seeds(): array
    {
        return ['seed 1' => [1], 'seed 77' => [77], 'seed 4242' => [4242], 'seed 2026' => [2026]];
    }

    #[DataProvider('seeds')]
    public function test_other_seeds_hold_the_same_invariants(int $seed): void
    {
        mt_srand($seed);
        $journals = $this->randomJournals(100);

        $this->assertBooksBalance($journals);

        $end = $this->at('2026-06-30');
        $both = [...$journals, ...array_map(fn (PostedJournal $j) => $j->reverse($end, 'undo')->finalize(), $journals)];
        foreach (TrialBalance::from($both)->rows as $row) {
            $this->assertTrue($row->balance()->isZero(), $row->account->label());
        }
        foreach (GoldBalances::byAccount($both) as $row) {
            $this->assertTrue($row->isZero(), $row->account->label());
        }
    }

    public function test_reversing_half_the_journals_leaves_exactly_the_other_half(): void
    {
        mt_srand(20261129);
        $journals = $this->randomJournals(120);

        $reversed = [];
        $kept = [];
        foreach ($journals as $i => $journal) {
            if ($i % 2 === 0) {
                $reversed[] = $journal;
            } else {
                $kept[] = $journal;
            }
        }
        $end = $this->at('2026-06-30');
        $reversals = array_map(fn (PostedJournal $j) => $j->reverse($end, 'undo')->finalize(), $reversed);

        // originals + reversals of the even ones must look exactly like only the odd ones
        $withReversals = TrialBalance::from([...$journals, ...$reversals]);
        $onlyKept = TrialBalance::from($kept);
        foreach ($this->moneyPool as $account) {
            $this->assertSame($onlyKept->balanceOf($account)->toString(), $withReversals->balanceOf($account)->toString(), $account->label());
        }

        $gold = fn (array $set): array => array_map(
            fn ($r) => [$r->key, $r->netWeight()->toString(), $r->netFine()->toString()],
            array_values(array_filter(GoldBalances::byAccount($set), fn ($r) => ! $r->isZero())),
        );
        $this->assertSame($gold($kept), $gold([...$journals, ...$reversals]));
    }

    public function test_the_order_of_the_journals_never_changes_a_balance(): void
    {
        mt_srand(99);
        $journals = $this->randomJournals(80);

        // a deterministic Fisher-Yates shuffle
        $shuffled = $journals;
        mt_srand(5);
        for ($i = count($shuffled) - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$shuffled[$i], $shuffled[$j]] = [$shuffled[$j], $shuffled[$i]];
        }
        $this->assertNotSame($journals, $shuffled);
        $this->assertCount(80, $shuffled);

        $gold = fn (array $set): array => array_map(fn ($r) => [$r->key, $r->netWeight()->toString(), $r->netFine()->toString()], GoldBalances::byAccount($set));
        $reference = TrialBalance::from($journals);

        foreach ([array_reverse($journals), $shuffled] as $permutation) {
            $other = TrialBalance::from($permutation);
            foreach ($this->moneyPool as $account) {
                $this->assertSame($reference->balanceOf($account)->toString(), $other->balanceOf($account)->toString(), $account->label());
            }
            $this->assertSame($gold($journals), $gold($permutation));
        }
    }

    public function test_adding_one_paisa_or_one_hundred_thousandth_of_a_gram_to_any_valid_journal_makes_it_unpostable(): void
    {
        mt_srand(31337);
        $drafts = $this->randomDrafts(200);
        $moneyChecked = 0;
        $goldChecked = 0;

        foreach ($drafts as $draft) {
            $draft->finalize(); // control: the generated journal itself is valid

            if ($draft->moneyLines !== []) {
                foreach ([['debit', '0.01'], ['credit', '-0.01']] as [$side, $expectedDifference]) {
                    $perturbed = $side === 'debit'
                        ? $draft->debit($this->pick($this->moneyPool), '0.01')
                        : $draft->credit($this->pick($this->moneyPool), '0.01');
                    try {
                        $perturbed->finalize();
                        $this->fail('a journal that is 0.01 out of balance was posted');
                    } catch (UnbalancedJournalException $e) {
                        $this->assertSame(Unit::Money, $e->unit);
                        $this->assertSame($expectedDifference, $e->difference()->toString());
                    }
                }
                $moneyChecked++;
            }

            if ($draft->goldLines !== []) {
                foreach ([['in', '0.00001'], ['out', '-0.00001']] as [$direction, $expectedDifference]) {
                    $perturbed = $direction === 'in'
                        ? $draft->goldIn($this->pick($this->goldPool), '24K', '0.00001', '0.00001')
                        : $draft->goldOut($this->pick($this->goldPool), '24K', '0.00001', '0.00001');
                    try {
                        $perturbed->finalize();
                        $this->fail('a journal that is 0.00001 g out of balance was posted');
                    } catch (UnbalancedJournalException $e) {
                        $this->assertSame(Unit::Gold, $e->unit);
                        $this->assertSame($expectedDifference, $e->difference()->toString());
                    }
                }
                $goldChecked++;
            }
        }

        $this->assertGreaterThan(50, $moneyChecked);
        $this->assertGreaterThan(50, $goldChecked);
    }

    public function test_a_single_line_changed_by_a_tiny_amount_is_always_caught(): void
    {
        mt_srand(8128);

        foreach ($this->randomDrafts(100) as $draft) {
            if ($draft->moneyLines === []) {
                continue;
            }
            // rebuild the draft with the amount of ONE random money line changed by 0.01 (up)
            $target = mt_rand(0, count($draft->moneyLines) - 1);
            $rebuilt = JournalDraft::on($draft->date, $draft->memo);
            foreach ($draft->moneyLines as $i => $line) {
                $amount = $i === $target ? $line->amount->add('0.01') : $line->amount;
                $rebuilt = $rebuilt->moneyLine(new MoneyLine($line->account, $line->side, $amount, $line->party, $line->memo));
            }
            foreach ($draft->goldLines as $line) {
                $rebuilt = $rebuilt->goldLine($line);
            }

            try {
                $rebuilt->finalize();
                $this->fail('a journal with one line off by 0.01 was posted');
            } catch (UnbalancedJournalException $e) {
                $this->assertSame(Unit::Money, $e->unit);
                $this->assertSame($draft->moneyLines[$target]->side->value === 'debit' ? '0.01' : '-0.01', $e->difference()->toString());
            }
        }
    }
}
