<?php

namespace App\Support\Ledger\Exceptions;

/** Stored rows no longer form a valid journal (tampering or corruption). */
class CorruptLedgerException extends LedgerException
{
}
