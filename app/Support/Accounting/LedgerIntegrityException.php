<?php

namespace App\Support\Accounting;

use RuntimeException;

/**
 * Data that was valid when it was posted no longer adds up: a trial balance
 * that does not balance, a balance sheet that does not satisfy
 * assets = liabilities + equity + profit, or one account id carrying two
 * contradictory definitions.
 *
 * Journals built through JournalDraft::finalize() cannot cause this, so seeing
 * it means the stored data (or a hand-built aggregate) is corrupt - investigate,
 * never paper over it.
 */
final class LedgerIntegrityException extends RuntimeException
{
}
