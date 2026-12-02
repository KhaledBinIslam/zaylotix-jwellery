<?php

namespace App\Support\Ledger\Exceptions;

use RuntimeException;

/** Base class of every refusal raised by the ledger persistence layer. Messages are specific and in English. */
class LedgerException extends RuntimeException
{
}
