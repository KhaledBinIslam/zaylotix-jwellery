<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Profit and loss over the period of a TrialBalance:
 *
 *     net profit = total income - total expense        (negative = net loss)
 *
 * Income lines are credit - debit per income account, expense lines debit -
 * credit per expense account, so a refunded expense or a reversed sale shows
 * with the sign it really has.
 *
 * The statement summarises the trial balance you give it, so build THAT with the
 * period you want: TrialBalance::from($journals, $to, $from). The $from/$to
 * arguments here are an optional safety check - when given they must be the
 * same days as the trial balance's own period, otherwise a cumulative trial
 * balance could be mistaken for a single month.
 */
final readonly class IncomeStatement
{
    /**
     * @param  list<StatementLine>  $incomeLines
     * @param  list<StatementLine>  $expenseLines
     */
    private function __construct(
        public ?DateTimeImmutable $from,
        public ?DateTimeImmutable $to,
        public array $incomeLines,
        public array $expenseLines,
        public Decimal $totalIncome,
        public Decimal $totalExpense,
    ) {
    }

    /**
     * @throws InvalidArgumentException when $from/$to disagree with the trial balance's period
     */
    public static function from(TrialBalance $trialBalance, ?DateTimeImmutable $from = null, ?DateTimeImmutable $to = null): self
    {
        self::assertSameDay('start', $from, $trialBalance->from);
        self::assertSameDay('end', $to, $trialBalance->asOf);

        $income = [];
        $expense = [];
        $totalIncome = Decimal::zero();
        $totalExpense = Decimal::zero();

        foreach ($trialBalance->rows as $row) {
            if ($row->account->type === AccountType::Income) {
                $income[] = new StatementLine($row->account, $row->balance());
                $totalIncome = $totalIncome->add($row->balance());
            } elseif ($row->account->type === AccountType::Expense) {
                $expense[] = new StatementLine($row->account, $row->balance());
                $totalExpense = $totalExpense->add($row->balance());
            }
        }

        return new self($trialBalance->from, $trialBalance->asOf, $income, $expense, $totalIncome, $totalExpense);
    }

    /** Income minus expense; negative means a loss. */
    public function netProfit(): Decimal
    {
        return $this->totalIncome->sub($this->totalExpense);
    }

    public function isProfit(): bool
    {
        return $this->netProfit()->isPositive();
    }

    public function isLoss(): bool
    {
        return $this->netProfit()->isNegative();
    }

    private static function assertSameDay(string $which, ?DateTimeImmutable $given, ?DateTimeImmutable $actual): void
    {
        if ($given === null) {
            return;
        }

        if ($actual === null || Guard::day($given) !== Guard::day($actual)) {
            throw new InvalidArgumentException(sprintf(
                'Income statement period %s %s does not match the trial balance (%s). Build the trial balance with the same dates.',
                $which,
                Guard::day($given),
                $actual === null ? 'no limit' : Guard::day($actual),
            ));
        }
    }
}
