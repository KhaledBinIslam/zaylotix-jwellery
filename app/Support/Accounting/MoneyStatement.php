<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;
use DateTimeImmutable;

/**
 * A party's MONEY statement on one account (BDT only - the gold statement is a
 * separate result, see GoldStatement).
 *
 * Balances are on the ACCOUNT's normal side: for a customer on "Accounts
 * receivable" (asset) a positive balance is money the customer owes the shop;
 * for a supplier on "Accounts payable" (liability) a positive balance is money
 * the shop owes the supplier. openingBalance is on that same side.
 */
final readonly class MoneyStatement
{
    /** @param list<MoneyStatementRow> $rows chronological */
    public function __construct(
        public PartyRef $party,
        public AccountRef $account,
        public ?DateTimeImmutable $from,
        public ?DateTimeImmutable $to,
        public Decimal $openingBalance,
        public array $rows,
    ) {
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

    /** The balance after the last row (the opening balance when there are no rows). */
    public function closingBalance(): Decimal
    {
        return $this->rows === [] ? $this->openingBalance : $this->rows[array_key_last($this->rows)]->balance;
    }
}
