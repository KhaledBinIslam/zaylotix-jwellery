<?php

namespace App\Support\Mortgage;

use App\Support\Math\Decimal;
use DateTimeImmutable;

/**
 * What one event did to the account — one row of the ledger.
 *
 *  payment             amount = what was paid; interestPaid + principalPaid = amount and
 *                      unallocated is therefore always zero (an overpayment is rejected,
 *                      never kept). `allocation` is the order that was actually used.
 *  principal_increase  amount = the top-up.
 *  capitalization      amount = unpaid interest moved into the principal (engine-generated).
 *  renewal / extension amount = 0; maturityAfter shows the new maturity.
 *
 * principalAfter / interestDueAfter are the balances immediately after the event.
 */
final readonly class LedgerEntry
{
    public function __construct(
        public EventType $type,
        public DateTimeImmutable $date,
        public Decimal $amount,
        public Decimal $interestPaid,
        public Decimal $principalPaid,
        public Decimal $unallocated,
        public Decimal $principalAfter,
        public Decimal $interestDueAfter,
        public DateTimeImmutable $maturityAfter,
        public ?AllocationOrder $allocation = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(int $scale): array
    {
        return [
            'type' => $this->type->value,
            'date' => Dates::format($this->date),
            'amount' => $this->amount->toScale($scale),
            'interest_paid' => $this->interestPaid->toScale($scale),
            'principal_paid' => $this->principalPaid->toScale($scale),
            'unallocated' => $this->unallocated->toScale($scale),
            'principal_after' => $this->principalAfter->toScale($scale),
            'interest_due_after' => $this->interestDueAfter->toScale($scale),
            'maturity_after' => Dates::format($this->maturityAfter),
            'allocation' => $this->allocation?->value,
        ];
    }
}
