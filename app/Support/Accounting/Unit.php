<?php

namespace App\Support\Accounting;

/**
 * Which of the two PARALLEL ledgers an account belongs to.
 *
 * The money ledger (BDT) and the gold ledger (weight / purity) are separate
 * books: a money account can only be used on money lines and a gold account
 * only on gold lines, and their results are never added together.
 */
enum Unit: string
{
    case Money = 'money';
    case Gold = 'gold';
}
