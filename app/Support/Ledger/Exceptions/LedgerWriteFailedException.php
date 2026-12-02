<?php

namespace App\Support\Ledger\Exceptions;

/** The database refused the write for a reason not covered by a more specific exception. */
class LedgerWriteFailedException extends LedgerException
{
}
