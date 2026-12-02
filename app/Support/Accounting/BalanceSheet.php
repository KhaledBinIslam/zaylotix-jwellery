<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Financial position from a CUMULATIVE trial balance (built without a `from`
 * date, so every balance is a total since the first journal):
 *
 *     assets  =  liabilities + equity + current-period net profit
 *
 * "Current-period net profit" is income - expense still sitting in the income
 * and expense accounts, i.e. everything not yet closed into retained earnings.
 * (This library does not generate year-end closing entries; once the business
 * posts one, the profit moves into equity and this figure restarts from zero -
 * the identity holds either way.)
 *
 * Every line is on its account's normal side, so an abnormal balance (e.g.
 * partner drawings in equity, an overdrawn bank in assets) shows as a negative
 * line. For journals built by finalize() the identity ALWAYS holds, because each
 * journal balances; difference() / isBalanced() / assertBalanced() flag the
 * moment it does not (corrupt or hand-built totals). The difference equals the
 * trial balance's own debit-minus-credit difference.
 */
final readonly class BalanceSheet
{
    /**
     * @param  list<StatementLine>  $assets
     * @param  list<StatementLine>  $liabilities
     * @param  list<StatementLine>  $equity
     */
    private function __construct(
        public ?DateTimeImmutable $asOf,
        public array $assets,
        public array $liabilities,
        public array $equity,
        public Decimal $totalAssets,
        public Decimal $totalLiabilities,
        public Decimal $totalEquity,
        public Decimal $currentPeriodNetProfit,
    ) {
    }

    /**
     * @throws InvalidArgumentException when the trial balance covers only a period (has a `from` date)
     */
    public static function from(TrialBalance $trialBalance): self
    {
        if ($trialBalance->from !== null) {
            throw new InvalidArgumentException(
                'A balance sheet needs a cumulative trial balance (no "from" date): balances are totals since the first journal.'
            );
        }

        $lines = [AccountType::Asset->value => [], AccountType::Liability->value => [], AccountType::Equity->value => []];
        $totals = [AccountType::Asset->value => Decimal::zero(), AccountType::Liability->value => Decimal::zero(), AccountType::Equity->value => Decimal::zero()];
        $income = Decimal::zero();
        $expense = Decimal::zero();

        foreach ($trialBalance->rows as $row) {
            $type = $row->account->type;
            if ($type === AccountType::Income) {
                $income = $income->add($row->balance());
            } elseif ($type === AccountType::Expense) {
                $expense = $expense->add($row->balance());
            } else {
                $lines[$type->value][] = new StatementLine($row->account, $row->balance());
                $totals[$type->value] = $totals[$type->value]->add($row->balance());
            }
        }

        return new self(
            $trialBalance->asOf,
            $lines[AccountType::Asset->value],
            $lines[AccountType::Liability->value],
            $lines[AccountType::Equity->value],
            $totals[AccountType::Asset->value],
            $totals[AccountType::Liability->value],
            $totals[AccountType::Equity->value],
            $income->sub($expense),
        );
    }

    /** Liabilities + equity + current-period net profit: the right-hand side of the identity. */
    public function totalLiabilitiesAndEquity(): Decimal
    {
        return $this->totalLiabilities->add($this->totalEquity)->add($this->currentPeriodNetProfit);
    }

    /** Assets minus (liabilities + equity + net profit); zero when the sheet balances. */
    public function difference(): Decimal
    {
        return $this->totalAssets->sub($this->totalLiabilitiesAndEquity());
    }

    public function isBalanced(): bool
    {
        return $this->difference()->isZero();
    }

    /** @throws LedgerIntegrityException when assets != liabilities + equity + net profit */
    public function assertBalanced(): void
    {
        if (! $this->isBalanced()) {
            throw new LedgerIntegrityException(sprintf(
                'Balance sheet does not balance: assets %s vs liabilities %s + equity %s + net profit %s = %s (difference %s).',
                $this->totalAssets->toString(),
                $this->totalLiabilities->toString(),
                $this->totalEquity->toString(),
                $this->currentPeriodNetProfit->toString(),
                $this->totalLiabilitiesAndEquity()->toString(),
                $this->difference()->toString(),
            ));
        }
    }
}
