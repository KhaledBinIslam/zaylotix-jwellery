<?php

namespace Tests\Feature\Ledger;

use App\Models\Shop;
use App\Support\Accounting\AccountRef;
use App\Support\Accounting\BalanceSheet;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\GoldBalance;
use App\Support\Accounting\GoldBalances;
use App\Support\Accounting\GoldStatement;
use App\Support\Accounting\IncomeStatement;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\MoneyStatement;
use App\Support\Accounting\PartyLedger;
use App\Support\Accounting\PartyRef;
use App\Support\Accounting\PostedJournal;
use App\Support\Accounting\StatementLine;
use App\Support\Accounting\TrialBalance;
use App\Support\Accounting\TrialBalanceRow;
use App\Support\Accounting\Unit;
use App\Support\Ledger\LedgerVerifier;
use DateTimeImmutable;
use Illuminate\Support\Facades\Artisan;

/**
 * The SQL aggregate path (LedgerService reports) must equal the accounting library run over the journals read
 * back from the database — every figure compared as an exact string — on a generated ledger: >= 200 balanced
 * journals from a SEEDED pseudo-random generator (reproducible), money and gold, several parties, the main shop,
 * two branches and branch-less journals, reversals and reversals of reversals.
 */
class ReportsMatchLibraryTest extends LedgerTestCase
{
    private const SEED = 20261129;

    /** @var list<Shop> */
    private array $branches;

    /** @var array<string, AccountRef> */
    private array $a;

    /** @var list<PartyRef> */
    private array $parties;

    public function test_sql_reports_equal_the_library_on_a_generated_ledger(): void
    {
        $this->generate(230);
        $ledger = $this->ledger();

        $all = iterator_to_array($ledger->journals(chunkSize: 37), false);
        $this->assertGreaterThanOrEqual(230, count($all));
        $this->assertGreaterThan(20, count(array_filter($all, fn (PostedJournal $j) => $j->isReversal())));
        $this->assertGreaterThan(0, count(array_filter($all, fn (PostedJournal $j) => $j->isReversal() && $j->reversalOf->isReversal())), 'the data includes a reversal of a reversal');
        $this->assertGreaterThan(80, count(array_filter($all, fn (PostedJournal $j) => $j->hasGold())));
        $this->assertSame(range(1, count($all)), array_map(fn (PostedJournal $j) => (int) $this->number($j), $all), 'streamed in number order, all of them');

        $asOfs = [$this->day('2026-01-15'), $this->day('2026-02-10'), $this->day('2026-12-31')];
        $branchIds = [null, $this->shop->id, $this->branches[0]->id, $this->branches[1]->id];
        $checked = 0;

        foreach ($branchIds as $branch) {
            foreach ($asOfs as $asOf) {
                $this->assertSame($this->tb(TrialBalance::from($all, $asOf, null, $branch)), $this->tb($ledger->trialBalance($asOf, $branch)), "trial balance asOf {$asOf->format('Y-m-d')} branch ".($branch ?? 'all'));
                $this->assertSame($this->bs(BalanceSheet::from(TrialBalance::from($all, $asOf, null, $branch))), $this->bs($ledger->balanceSheet($asOf, $branch)));
                $this->assertSame($this->gold(GoldBalances::byAccount($all, $asOf, null, $branch)), $this->gold($ledger->goldBalances($asOf, null, $branch)));
                $this->assertSame($this->gold(GoldBalances::byParty($all, $asOf, null, $branch)), $this->gold($ledger->goldBalancesByParty($asOf, null, $branch)));
                $this->assertSame($this->gold(GoldBalances::byPurity($all, $asOf, null, $branch)), $this->gold($ledger->goldBalancesByPurity($asOf, null, $branch)));
                $checked += 5;
            }

            $from = $this->day('2026-01-20');
            $to = $this->day('2026-02-20');
            $this->assertSame($this->tb(TrialBalance::from($all, $to, $from, $branch)), $this->tb($ledger->periodTrialBalance($from, $to, $branch)));
            $this->assertSame($this->is(IncomeStatement::from(TrialBalance::from($all, $to, $from, $branch), $from, $to)), $this->is($ledger->incomeStatement($from, $to, $branch)));
            $this->assertSame($this->gold(GoldBalances::byAccount($all, $to, $from, $branch)), $this->gold($ledger->goldBalances($to, $from, $branch)));
            $this->assertSame($this->gold(GoldBalances::byParty($all, $to, $from, $branch, $this->a['due'])), $this->gold($ledger->goldBalancesByParty($to, $from, $branch, $this->a['due'])));
            $checked += 4;
        }

        foreach ($this->parties as $party) {
            foreach ([null, $this->day('2026-02-01')] as $asOf) {
                $balances = $ledger->partyBalances($party, $asOf);

                foreach ($this->a as $account) {
                    if ($account->unit === Unit::Money) {
                        $expected = PartyLedger::moneyStatement($all, $party, $account, null, $asOf)->closingBalance()->toString();
                        $this->assertSame($expected, $balances->moneyBalance($account)->toString(), "{$party->key()} money on {$account->code}");
                    } else {
                        foreach (['22K', '21K', '18K'] as $purity) {
                            $lib = GoldBalances::byPurity($all, $asOf, null, null, $account, $party);
                            $libRow = array_values(array_filter($lib, fn (GoldBalance $b) => $b->purity === $purity))[0] ?? null;
                            $mine = array_values(array_filter($balances->gold, fn (GoldBalance $b) => $b->account->equals($account) && $b->purity === $purity))[0] ?? null;
                            $this->assertSame($libRow === null ? null : $this->g($libRow), $mine === null ? null : $this->g($mine), "{$party->key()} gold {$purity} on {$account->code}");
                        }
                    }
                    $checked++;
                }

                $this->assertSame(
                    $this->gold(GoldBalances::byPurity($all, $asOf, null, null, $this->a['due'], $party)),
                    $this->gold($ledger->goldBalancesByPurity($asOf, null, null, $this->a['due'], $party)),
                );
            }

            foreach ([[null, null], [$this->day('2026-01-25'), $this->day('2026-02-25')]] as [$from, $to]) {
                foreach ($this->a as $account) {
                    if ($account->unit === Unit::Money) {
                        $this->assertSame($this->ms(PartyLedger::moneyStatement($all, $party, $account, $from, $to)), $this->ms($ledger->moneyStatement($party, $account, $from, $to)));
                    } else {
                        $this->assertSame($this->gs(PartyLedger::goldStatement($all, $party, $account, $from, $to)), $this->gs($ledger->goldStatement($party, $account, $from, $to)));
                        $this->assertSame($this->gs(PartyLedger::goldStatement($all, $party, $account, $from, $to, purity: '22K')), $this->gs($ledger->goldStatement($party, $account, $from, $to, '22K')));
                    }
                    $checked++;
                }
            }
        }

        $this->assertGreaterThan(500, $checked);

        // the whole generated ledger passes the independent SQL verification
        $this->assertSame(0, Artisan::call('zaylotix:ledger:verify'), Artisan::output());
        $this->assertTrue(LedgerVerifier::verify($this->shop->id)['ok']);

        // and every figure still balances
        $tb = $ledger->trialBalance($this->day('2026-12-31'));
        $this->assertTrue($tb->isBalanced());
        $fine = '0';
        foreach ($ledger->goldBalances() as $row) {
            $fine = \App\Support\Math\Decimal::of($fine)->add($row->netFine())->toString();
        }
        $this->assertSame('0', $fine, 'fine gold is conserved across all accounts');
    }

    // ------------------------------------------------------------------ generator

    private function generate(int $journals): void
    {
        mt_srand(self::SEED);
        $this->branches = [$this->createBranch($this->shop), $this->createBranch($this->shop)];
        $branchChoices = [null, $this->shop->id, $this->branches[0]->id, $this->branches[1]->id];

        $this->a = [
            'cash' => $this->acc(T::CASH_IN_HAND), 'bank' => $this->acc(T::BANK), 'ar' => $this->acc(T::ACCOUNTS_RECEIVABLE),
            'sales' => $this->acc(T::SALES_GOLD_JEWELLERY), 'making' => $this->acc(T::MAKING_CHARGE_INCOME), 'vat' => $this->acc(T::VAT_PAYABLE),
            'ap' => $this->acc(T::ACCOUNTS_PAYABLE), 'adv' => $this->acc(T::CUSTOMER_ADVANCES), 'rent' => $this->acc(T::RENT_EXPENSE),
            'disc' => $this->acc(T::DISCOUNTS_GIVEN), 'capital' => $this->acc(T::CAPITAL),
            'stock' => $this->acc(T::GOLD_STOCK), 'due' => $this->acc(T::CUSTOMER_GOLD_DUE), 'dep' => $this->acc(T::CUSTOMER_GOLD_DEPOSITS),
            'kar' => $this->acc(T::KARIGAR_GOLD), 'old' => $this->acc(T::OLD_GOLD_STOCK), 'waste' => $this->acc(T::WASTAGE_GOLD),
        ];
        $customers = [PartyRef::customer(1), PartyRef::customer(2), PartyRef::customer(3), PartyRef::customer(4)];
        $karigars = [PartyRef::karigar(1), PartyRef::karigar(2)];
        $suppliers = [PartyRef::supplier(1)];
        $this->parties = [...$customers, ...$karigars, ...$suppliers];
        $pick = fn (array $xs) => $xs[mt_rand(0, count($xs) - 1)];

        /** @var list<PostedJournal> $posted */
        $posted = [];
        $reversed = [];
        $i = 0;

        while (count($posted) < $journals) {
            $i++;
            $day = $this->day('2026-01-01')->modify('+'.mt_rand(0, 58).' days');

            if ($posted !== [] && mt_rand(1, 100) <= 14) {
                $target = $pick($posted);
                if (! isset($reversed[(string) $target->id])) {
                    $date = $day->format('Y-m-d') < $target->accountingDate() ? $target->date : $day;
                    $posted[] = $this->ledger()->reverse($target, $date, "Correction {$i}");
                    $reversed[(string) $target->id] = true;

                    continue;
                }
            }

            $draft = JournalDraft::on($day, "Generated {$i}")->withBranch($pick($branchChoices))->withSource('test', $i);
            if (mt_rand(0, 1) === 1) {
                $draft = $draft->withIdempotencyKey("test:{$i}:post");
            }

            $kind = mt_rand(1, 3); // 1 money, 2 gold, 3 both
            if ($kind !== 2) {
                $draft = $this->moneyPart($draft, $pick($customers), $pick($suppliers), $pick);
            }
            if ($kind !== 1) {
                $draft = $this->goldPart($draft, $pick($customers), $pick($karigars), $pick);
            }

            $posted[] = $this->ledger()->post($draft);
        }
    }

    private function moneyPart(JournalDraft $d, PartyRef $customer, PartyRef $supplier, callable $pick): JournalDraft
    {
        $a = $this->a;
        $x = mt_rand(1, 5_000_000);
        $y = mt_rand(1, 900_000);
        $m = fn (int $minor) => intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);

        return match (mt_rand(1, 6)) {
            // sale: Dr cash/AR = sales + vat
            1 => $d->debit($pick([$a['cash'], $a['bank']]), $m($x + $y))->credit($a['sales'], $m($x))->credit($a['vat'], $m($y)),
            2 => $d->debit($a['ar'], $m($x + $y), $customer, 'on credit')->credit($a['sales'], $m($x))->credit($a['making'], $m($y)),
            3 => $d->debit($a['cash'], $m($x))->credit($a['ar'], $m($x), $customer),
            4 => $d->debit($a['rent'], $m($y))->debit($a['disc'], $m($x))->credit($a['bank'], $m($x + $y)),
            5 => $d->debit($a['cash'], $m($x))->credit($a['adv'], $m($x), $customer, 'advance'),
            6 => $d->debit($a['ap'], $m($y), $supplier)->credit($pick([$a['cash'], $a['capital']]), $m($y)),
        };
    }

    private function goldPart(JournalDraft $d, PartyRef $customer, PartyRef $karigar, callable $pick): JournalDraft
    {
        $a = $this->a;
        $g = fn (int $minor) => intdiv($minor, 100000).'.'.str_pad((string) ($minor % 100000), 5, '0', STR_PAD_LEFT);
        $purity = $pick(['22K', '21K', '18K']);
        $f1 = mt_rand(1, 3_000_000);
        $f2 = mt_rand(1, 900_000);
        $w = fn (int $fine) => $fine + mt_rand(0, intdiv($fine, 8));

        return match (mt_rand(1, 5)) {
            // lend customer gold / customer returns gold
            1 => $d->goldIn($a['due'], $purity, $g($w1 = $w($f1)), $g($f1), $customer)->goldOut($a['stock'], $purity, $g($w1), $g($f1)),
            2 => $d->goldOut($a['due'], $purity, $g($w1 = $w($f1)), $g($f1), $customer)->goldIn($a['stock'], $purity, $g($w1), $g($f1)),
            // customer deposits gold (shop owes it back)
            3 => $d->goldIn($a['old'], $purity, $g($w1 = $w($f1 + $f2)), $g($f1 + $f2))->goldOut($a['dep'], $purity, $g($w($f1)), $g($f1), $customer)->goldOut($a['dep'], $purity, $g($w($f2)), $g($f2), $customer, 'second piece'),
            // karigar receives gold for making / returns finished work with wastage
            4 => $d->goldIn($a['kar'], $purity, $g($w1 = $w($f1)), $g($f1), $karigar)->goldOut($a['stock'], '24K', $g($f1), $g($f1)),
            5 => $d->goldOut($a['kar'], $purity, $g($w1 = $w($f1 + $f2)), $g($f1 + $f2), $karigar)->goldIn($a['stock'], $purity, $g($w($f1)), $g($f1))->goldIn($a['waste'], $purity, $g($f2), $g($f2)),
        };
    }

    private function number(PostedJournal $j): int
    {
        return (int) \Illuminate\Support\Facades\DB::table('journals')->where('id', $j->id)->value('number');
    }

    // ------------------------------------------------------------------ exact string snapshots

    private function tb(TrialBalance $tb): array
    {
        return [
            'rows' => array_map(fn (TrialBalanceRow $r) => [$r->account->key(), $r->account->code, $r->debit->toString(), $r->credit->toString(), $r->balance()->toString()], $tb->rows),
            'totals' => [$tb->totalDebit()->toString(), $tb->totalCredit()->toString(), $tb->isBalanced()],
            'period' => [$tb->asOf?->format('Y-m-d'), $tb->from?->format('Y-m-d')],
        ];
    }

    private function lines(array $lines): array
    {
        return array_map(fn (StatementLine $l) => [$l->account->key(), $l->amount->toString()], $lines);
    }

    private function bs(BalanceSheet $bs): array
    {
        return [$this->lines($bs->assets), $this->lines($bs->liabilities), $this->lines($bs->equity),
            $bs->totalAssets->toString(), $bs->totalLiabilities->toString(), $bs->totalEquity->toString(), $bs->currentPeriodNetProfit->toString(), $bs->isBalanced()];
    }

    private function is(IncomeStatement $is): array
    {
        return [$this->lines($is->incomeLines), $this->lines($is->expenseLines), $is->totalIncome->toString(), $is->totalExpense->toString(), $is->netProfit()->toString()];
    }

    private function g(GoldBalance $b): array
    {
        return [$b->inWeight->toString(), $b->outWeight->toString(), $b->inFine->toString(), $b->outFine->toString()];
    }

    /** @param list<GoldBalance> $rows */
    private function gold(array $rows): array
    {
        return array_map(fn (GoldBalance $b) => [$b->key, $b->account?->key(), $b->party?->key(), $b->purity, ...$this->g($b), $b->balanceWeight()->toString(), $b->balanceFine()->toString()], $rows);
    }

    private function ms(MoneyStatement $s): array
    {
        return [$s->openingBalance->toString(), $s->closingBalance()->toString(), $s->totalDebit()->toString(), $s->totalCredit()->toString(),
            array_map(fn ($r) => [$r->date->format(DATE_ATOM), (string) $r->journalId, $r->sourceType, (string) $r->sourceId, $r->memo, $r->debit->toString(), $r->credit->toString(), $r->balance->toString()], $s->rows)];
    }

    private function gs(GoldStatement $s): array
    {
        return [$s->purity, $s->openingWeight->toString(), $s->openingFine->toString(), $s->closingWeight()->toString(), $s->closingFine()->toString(),
            array_map(fn ($r) => [$r->date->format(DATE_ATOM), (string) $r->journalId, $r->memo, $r->purity, $r->weightIn->toString(), $r->weightOut->toString(), $r->fineIn->toString(), $r->fineOut->toString(), $r->balanceWeight->toString(), $r->balanceFine->toString()], $s->rows)];
    }
}
