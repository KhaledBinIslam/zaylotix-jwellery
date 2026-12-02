<?php

namespace App\Support\Mortgage;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Renewal: a NEW TERM on the same pledge.
 *
 * A renewal never moves money by itself. What it does:
 *   - sets the new maturity date;
 *   - starts a new term on the renewal date (the monthly cycle used by capitalisation and by
 *     the schedule is counted from here from now on);
 *   - re-bases flat_on_original to the principal outstanding on the renewal date;
 *   - leaves principal, interest accrued, interest paid and interest due exactly as they were.
 *     Interest still unpaid is CARRIED FORWARD as interest due — it is not added to the principal.
 *
 * $interestSettled is an ASSERTION about the customer's account on that day: when true, the
 * engine checks that no interest is due on the renewal date (so record the interest payment
 * first, on the same date or earlier) and rejects the renewal otherwise. When false (the
 * default) nothing is asserted and any unpaid interest simply carries on.
 */
final class RenewalEvent implements MortgageEvent
{
    private function __construct(
        private readonly DateTimeImmutable $date,
        private readonly DateTimeImmutable $newMaturity,
        private readonly bool $interestSettled,
    ) {
    }

    public static function on(DateTimeInterface|string $date, DateTimeInterface|string $newMaturity, bool $interestSettled = false): self
    {
        $date = Dates::from($date);
        $newMaturity = Dates::from($newMaturity);

        if ($newMaturity <= $date) {
            throw new InvalidArgumentException('The new maturity date of a renewal must be after the renewal date.');
        }

        return new self($date, $newMaturity, $interestSettled);
    }

    public function date(): DateTimeImmutable
    {
        return $this->date;
    }

    public function type(): EventType
    {
        return EventType::Renewal;
    }

    public function newMaturity(): DateTimeImmutable
    {
        return $this->newMaturity;
    }

    public function interestSettled(): bool
    {
        return $this->interestSettled;
    }

    public function toArray(): array
    {
        return [
            'type' => EventType::Renewal->value,
            'date' => Dates::format($this->date),
            'new_maturity' => Dates::format($this->newMaturity),
            'interest_settled' => $this->interestSettled,
        ];
    }
}
