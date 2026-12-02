<?php

namespace App\Support\Ledger\Exceptions;

/** The journal has already been reversed (a journal can be reversed exactly once). */
class AlreadyReversedException extends LedgerException
{
}
