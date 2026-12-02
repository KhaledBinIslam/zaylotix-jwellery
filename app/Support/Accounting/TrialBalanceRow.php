<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;

/**
 * One account of a trial balance.
 *
 * debit / credit are the TOTALS posted on each side (movement), balance() is
 * the net on the account's NORMAL side:
 *
 *   asset, expense              balance = debit  - credit
 *   liability, equity, income   balance = credit - debit
 *
 * A positive balance means "the account carries its normal balance" (cash in
 * hand, money owed to a supplier, sales earned ...). A NEGATIVE balance is the
 * abnormal side: an overdrawn bank account, a customer who has overpaid, an
 * expense that was refunded.
 */
final readonly class TrialBalanceRow
{
    public function __construct(
        public AccountRef $account,
        public Decimal $debit,
        public Decimal $credit,
    ) {
    }

    /** Net on the account's normal side (see class docblock for the sign). */
    public function balance(): Decimal
    {
        return $this->account->type->isDebitNormal()
            ? $this->debit->sub($this->credit)
            : $this->credit->sub($this->debit);
    }

    /** Classic trial-balance "debit balance" column: debit - credit when positive, else 0. */
    public function netDebit(): Decimal
    {
        return $this->debit->sub($this->credit)->max(0);
    }

    /** Classic trial-balance "credit balance" column: credit - debit when positive, else 0. */
    public function netCredit(): Decimal
    {
        return $this->credit->sub($this->debit)->max(0);
    }
}
