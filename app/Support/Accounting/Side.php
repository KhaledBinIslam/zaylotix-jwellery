<?php

namespace App\Support\Accounting;

/**
 * The two sides of a MONEY (BDT) ledger line.
 *
 * A debit increases debit-normal accounts (asset, expense) and decreases
 * credit-normal ones (liability, equity, income); a credit does the opposite.
 */
enum Side: string
{
    case Debit = 'debit';
    case Credit = 'credit';

    public function opposite(): self
    {
        return match ($this) {
            self::Debit => self::Credit,
            self::Credit => self::Debit,
        };
    }
}
