<?php

namespace App\Support\Mortgage;

use App\Support\Math\Decimal;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Money received from the customer. It is split between interest and principal according
 * to the policy's allocation order, or the order given here for this payment only.
 * A payment larger than everything owed that day is rejected (OverpaymentException).
 */
final class PaymentEvent implements MortgageEvent
{
    private function __construct(
        private readonly DateTimeImmutable $date,
        private readonly Decimal $amount,
        private readonly ?AllocationOrder $allocation,
    ) {
    }

    /** @param  mixed  $amount  string|int|Decimal, must be greater than zero */
    public static function on(DateTimeInterface|string $date, mixed $amount, ?AllocationOrder $allocation = null): self
    {
        $amount = Decimal::of($amount);
        if (! $amount->isPositive()) {
            throw new InvalidArgumentException('A payment must be greater than zero.');
        }

        return new self(Dates::from($date), $amount, $allocation);
    }

    public function date(): DateTimeImmutable
    {
        return $this->date;
    }

    public function type(): EventType
    {
        return EventType::Payment;
    }

    public function amount(): Decimal
    {
        return $this->amount;
    }

    /** The per-payment override, or null to use the policy's allocation order. */
    public function allocation(): ?AllocationOrder
    {
        return $this->allocation;
    }

    public function toArray(): array
    {
        return [
            'type' => EventType::Payment->value,
            'date' => Dates::format($this->date),
            'amount' => $this->amount->toString(),
            'allocation' => $this->allocation?->value,
        ];
    }
}
