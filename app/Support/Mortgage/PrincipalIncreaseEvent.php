<?php

namespace App\Support\Mortgage;

use App\Support\Math\Decimal;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * A top-up: the shop lends more against the same pledge. The extra principal is charged
 * interest from this date (simple: on the outstanding principal; flat: the flat base rises
 * by the same amount; fixed_per_month: no change to the fixed amount).
 */
final class PrincipalIncreaseEvent implements MortgageEvent
{
    private function __construct(
        private readonly DateTimeImmutable $date,
        private readonly Decimal $amount,
    ) {
    }

    /** @param  mixed  $amount  string|int|Decimal, must be greater than zero */
    public static function on(DateTimeInterface|string $date, mixed $amount): self
    {
        $amount = Decimal::of($amount);
        if (! $amount->isPositive()) {
            throw new InvalidArgumentException('A principal increase must be greater than zero.');
        }

        return new self(Dates::from($date), $amount);
    }

    public function date(): DateTimeImmutable
    {
        return $this->date;
    }

    public function type(): EventType
    {
        return EventType::PrincipalIncrease;
    }

    public function amount(): Decimal
    {
        return $this->amount;
    }

    public function toArray(): array
    {
        return [
            'type' => EventType::PrincipalIncrease->value,
            'date' => Dates::format($this->date),
            'amount' => $this->amount->toString(),
        ];
    }
}
