<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;

/**
 * One of the two ledgers of a journal does not balance. The message and
 * difference() state EXACTLY by how much - there is no tolerance anywhere.
 *
 *  - money: total debits must equal total credits, to the paisa.
 *  - gold:  total FINE grams in must equal total FINE grams out, to the 5th
 *           decimal (net weights may differ, e.g. 22K in / 24K out).
 */
final class UnbalancedJournalException extends InvalidJournalException
{
    private function __construct(
        string $message,
        public readonly Unit $unit,
        /** Total debits (money) or total fine grams in (gold). */
        public readonly Decimal $totalIn,
        /** Total credits (money) or total fine grams out (gold). */
        public readonly Decimal $totalOut,
    ) {
        parent::__construct($message);
    }

    public static function money(Decimal $debits, Decimal $credits): self
    {
        $difference = $debits->sub($credits);

        return new self(sprintf(
            'Money lines are unbalanced: total debits %s vs total credits %s, difference %s (%s).',
            $debits->toScale(MoneyLine::SCALE),
            $credits->toScale(MoneyLine::SCALE),
            $difference->abs()->toScale(MoneyLine::SCALE),
            $difference->isPositive() ? 'debits exceed credits' : 'credits exceed debits',
        ), Unit::Money, $debits, $credits);
    }

    public static function gold(Decimal $fineIn, Decimal $fineOut): self
    {
        $difference = $fineIn->sub($fineOut);

        return new self(sprintf(
            'Gold lines are unbalanced: fine weight in %s g vs fine weight out %s g, difference %s g (%s).',
            $fineIn->toScale(GoldLine::SCALE),
            $fineOut->toScale(GoldLine::SCALE),
            $difference->abs()->toScale(GoldLine::SCALE),
            $difference->isPositive() ? 'in exceeds out' : 'out exceeds in',
        ), Unit::Gold, $fineIn, $fineOut);
    }

    /** Debits - credits (money) or fine in - fine out (gold). Never zero for this exception. */
    public function difference(): Decimal
    {
        return $this->totalIn->sub($this->totalOut);
    }
}
