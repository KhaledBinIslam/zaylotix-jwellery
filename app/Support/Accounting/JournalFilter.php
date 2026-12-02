<?php

namespace App\Support\Accounting;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Selects the journals an aggregate (trial balance, gold balances, party
 * statement) should look at. Pure, no I/O.
 *
 * Date semantics - by calendar DAY, never by time of day:
 *   asOf  inclusive: every journal dated on or before that day, however late
 *         in the day it was stamped
 *   from  inclusive: every journal dated on or after that day
 * Days are read in each DateTimeImmutable's own timezone (see Guard::day()).
 *
 * Branch: when $branchId is given only journals of that branch are kept; a
 * journal with no branch is NOT part of any specific branch. Null = everything.
 */
final class JournalFilter
{
    /**
     * @param  array<array-key, mixed>  $journals  PostedJournal instances, in any order
     * @return list<PostedJournal> the kept journals, in input order
     *
     * @throws InvalidArgumentException for a non-journal element or a "from" day after the "asOf" day
     */
    public static function apply(
        array $journals,
        ?DateTimeImmutable $asOf = null,
        ?DateTimeImmutable $from = null,
        int|string|null $branchId = null,
    ): array {
        $asOfDay = $asOf === null ? null : Guard::day($asOf);
        $fromDay = $from === null ? null : Guard::day($from);

        if ($asOfDay !== null && $fromDay !== null && $fromDay > $asOfDay) {
            throw new InvalidArgumentException("The period start ({$fromDay}) is after its end ({$asOfDay}).");
        }

        $kept = [];
        foreach ($journals as $journal) {
            if (! $journal instanceof PostedJournal) {
                throw new InvalidArgumentException('Expected a list of PostedJournal, got '.get_debug_type($journal).'.');
            }

            $day = $journal->accountingDate();
            if ($asOfDay !== null && $day > $asOfDay) {
                continue;
            }
            if ($fromDay !== null && $day < $fromDay) {
                continue;
            }
            if ($branchId !== null && ! Guard::sameId($journal->branchId, $branchId)) {
                continue;
            }

            $kept[] = $journal;
        }

        return $kept;
    }
}
