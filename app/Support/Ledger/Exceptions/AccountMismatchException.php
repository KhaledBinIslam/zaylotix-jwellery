<?php

namespace App\Support\Ledger\Exceptions;

/** An account reference in the draft disagrees with the database row (type/unit). */
class AccountMismatchException extends LedgerException
{
}
