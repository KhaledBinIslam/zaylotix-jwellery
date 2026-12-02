<?php

namespace App\Support\Mortgage;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Extension: the maturity date is pushed later. NO financial change whatsoever — no new
 * term, no re-basing, no effect on principal or interest — only the maturity date (and so
 * the status) moves. The new date must be later than the maturity then in force.
 */
final class ExtensionEvent implements MortgageEvent
{
    private function __construct(
        private readonly DateTimeImmutable $date,
        private readonly DateTimeImmutable $newMaturity,
    ) {
    }

    public static function on(DateTimeInterface|string $date, DateTimeInterface|string $newMaturity): self
    {
        $date = Dates::from($date);
        $newMaturity = Dates::from($newMaturity);

        if ($newMaturity <= $date) {
            throw new InvalidArgumentException('The new maturity date of an extension must be after the extension date.');
        }

        return new self($date, $newMaturity);
    }

    public function date(): DateTimeImmutable
    {
        return $this->date;
    }

    public function type(): EventType
    {
        return EventType::Extension;
    }

    public function newMaturity(): DateTimeImmutable
    {
        return $this->newMaturity;
    }

    public function toArray(): array
    {
        return [
            'type' => EventType::Extension->value,
            'date' => Dates::format($this->date),
            'new_maturity' => Dates::format($this->newMaturity),
        ];
    }
}
