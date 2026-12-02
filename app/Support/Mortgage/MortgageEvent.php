<?php

namespace App\Support\Mortgage;

use DateTimeImmutable;

/**
 * Something that happens to a mortgage account on a calendar day. Events are immutable value
 * objects; the account replays them in the order given (dates must not go backwards; events
 * on the same day are applied in list order).
 */
interface MortgageEvent
{
    /** The calendar day (00:00 UTC) the event takes effect — at the START of that day. */
    public function date(): DateTimeImmutable;

    /** Never EventType::Capitalization (engine-generated only). */
    public function type(): EventType;

    /**
     * Storage-friendly form; MortgageEventFactory::fromArray() is its inverse.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array;
}
