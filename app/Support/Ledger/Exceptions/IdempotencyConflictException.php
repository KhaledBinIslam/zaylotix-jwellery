<?php

namespace App\Support\Ledger\Exceptions;

/** The idempotency key was already used for a journal with different content. */
class IdempotencyConflictException extends LedgerException
{
}
