<?php

namespace App\Support\Ledger\Exceptions;

/** The accounting date is on or before the business's lock date (setting ledger.locked_through). */
class LedgerLockedException extends LedgerException
{
}
