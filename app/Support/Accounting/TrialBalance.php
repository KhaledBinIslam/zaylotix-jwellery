<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The MONEY ledger summarised per account over a set of posted journals.
 * (Gold-unit accounts never appear here; see GoldBalances.)
 *
 * Period: journals dated from the `from` day (inclusive, null = since the
 * first journal) through the `asOf` day (inclusive, null = no upper limit).
 * Branch: optional branch-id filter. See JournalFilter for the exact semantics.
 *
 *   TrialBalance::from($journals, $asOf)              cumulative balances at a date
 *   TrialBalance::from($journals, $to, $from)         movement within a period
 *   TrialBalance::from($journals, $asOf, branchId: 3) one branch
 *
 * Sign convention (see TrialBalanceRow): the per-account `balance()` is the net
 * on the account's NORMAL side, positive = normal, negative = abnormal.
 * Grand totals are the sums of the debit and credit MOVEMENT columns, so
 * isBalanced() is simply "total debits == total credits". It is always true for
 * journals built by JournalDraft::finalize(); it is a guard against corrupt or
 * hand-built data, and the statements refuse to hide it.
 *
 * Rows are ordered by account code (natural order).
 */
final readonly class TrialBalance
{
    /** @var list<TrialBalanceRow> */
    public array $rows;

    /** @param list<TrialBalanceRow> $rows */
    private function __construct(
        array $rows,
        public ?DateTimeImmutable $asOf,
        public ?DateTimeImmutable $from,
        public int|string|null $branchId,
    ) {
        usort($rows, static fn (TrialBalanceRow $a, TrialBalanceRow $b): int => strnatcmp($a->account->code, $b->account->code)
            ?: strnatcmp($a->account->key(), $b->account->key()));

        $this->rows = $rows;
    }

    /**
     * @param  array<array-key, PostedJournal>  $journals
     *
     * @throws LedgerIntegrityException when one account id is used with two different types/units
     */
    public static function from(
        array $journals,
        ?DateTimeImmutable $asOf = null,
        ?DateTimeImmutable $from = null,
        int|string|null $branchId = null,
    ): self {
        /** @var array<string, array{0: AccountRef, 1: Decimal, 2: Decimal}> $totals */
        $totals = [];

        foreach (JournalFilter::apply($journals, $asOf, $from, $branchId) as $journal) {
            foreach ($journal->moneyLines as $line) {
                $key = $line->account->key();
                $totals[$key] ??= [$line->account, Decimal::zero(), Decimal::zero()];
                $totals[$key][0]->assertSameDefinition($line->account);

                if ($line->side === Side::Debit) {
                    $totals[$key][1] = $totals[$key][1]->add($line->amount);
                } else {
                    $totals[$key][2] = $totals[$key][2]->add($line->amount);
                }
            }
        }

        return new self(
            array_map(static fn (array $t): TrialBalanceRow => new TrialBalanceRow($t[0], $t[1], $t[2]), array_values($totals)),
            $asOf,
            $from,
            $branchId,
        );
    }

    /**
     * Build from pre-aggregated totals (e.g. a SQL "SUM ... GROUP BY account" result)
     * instead of journals. Rows for the same account are added together.
     *
     * @param  list<array{account: AccountRef, debit: mixed, credit: mixed}>  $totals  debit/credit as string|int|Decimal >= 0
     */
    public static function fromTotals(array $totals, ?DateTimeImmutable $asOf = null, ?DateTimeImmutable $from = null): self
    {
        /** @var array<string, array{0: AccountRef, 1: Decimal, 2: Decimal}> $sums */
        $sums = [];

        foreach ($totals as $entry) {
            $account = $entry['account'] ?? null;
            if (! $account instanceof AccountRef) {
                throw new InvalidArgumentException("Each total needs an 'account' AccountRef.");
            }
            if ($account->unit !== Unit::Money) {
                throw InvalidJournalException::wrongUnit($account, Unit::Money);
            }

            $debit = Decimal::of($entry['debit'] ?? 0);
            $credit = Decimal::of($entry['credit'] ?? 0);
            if ($debit->isNegative() || $credit->isNegative()) {
                throw new InvalidArgumentException("Debit and credit totals cannot be negative (account {$account->label()}).");
            }

            $key = $account->key();
            $sums[$key] ??= [$account, Decimal::zero(), Decimal::zero()];
            $sums[$key][0]->assertSameDefinition($account);
            $sums[$key][1] = $sums[$key][1]->add($debit);
            $sums[$key][2] = $sums[$key][2]->add($credit);
        }

        return new self(
            array_map(static fn (array $t): TrialBalanceRow => new TrialBalanceRow($t[0], $t[1], $t[2]), array_values($sums)),
            $asOf,
            $from,
            null,
        );
    }

    /** The row of one account (by AccountRef or by its id), or null if it had no activity. */
    public function row(AccountRef|int|string $account): ?TrialBalanceRow
    {
        $key = $account instanceof AccountRef ? $account->key() : (string) $account;
        foreach ($this->rows as $row) {
            if ($row->account->key() === $key) {
                return $row;
            }
        }

        return null;
    }

    /** Balance on the account's normal side; zero for an account without activity. */
    public function balanceOf(AccountRef|int|string $account): Decimal
    {
        return $this->row($account)?->balance() ?? Decimal::zero();
    }

    /** Sum of the normal-side balances of every account of one type. */
    public function totalOf(AccountType $type): Decimal
    {
        $total = Decimal::zero();
        foreach ($this->rows as $row) {
            if ($row->account->type === $type) {
                $total = $total->add($row->balance());
            }
        }

        return $total;
    }

    public function totalDebit(): Decimal
    {
        $total = Decimal::zero();
        foreach ($this->rows as $row) {
            $total = $total->add($row->debit);
        }

        return $total;
    }

    public function totalCredit(): Decimal
    {
        $total = Decimal::zero();
        foreach ($this->rows as $row) {
            $total = $total->add($row->credit);
        }

        return $total;
    }

    /** Total debits minus total credits; zero when the books balance. */
    public function difference(): Decimal
    {
        return $this->totalDebit()->sub($this->totalCredit());
    }

    public function isBalanced(): bool
    {
        return $this->difference()->isZero();
    }
}
