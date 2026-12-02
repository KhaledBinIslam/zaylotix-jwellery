<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;
use DateTimeImmutable;

/**
 * A party's GOLD statement on one gold account: running NET weight and running
 * FINE weight in grams. It is a separate result from the money statement and
 * is never combined with it.
 *
 * Balances are on the account's normal direction: for a customer on "Customer
 * gold due" (asset) positive = gold the customer owes the shop; for a
 * customer on "Customer gold deposits" (liability) positive = gold the shop
 * owes the customer. Opening weight/fine are on that same side.
 *
 * The weight column adds different purities as plain grams, so it is only a
 * meaningful balance for a single purity (pass `purity` to restrict the
 * statement to one); the fine column is always comparable.
 */
final readonly class GoldStatement
{
    /** @param list<GoldStatementRow> $rows chronological */
    public function __construct(
        public PartyRef $party,
        public AccountRef $account,
        public ?string $purity,
        public ?DateTimeImmutable $from,
        public ?DateTimeImmutable $to,
        public Decimal $openingWeight,
        public Decimal $openingFine,
        public array $rows,
    ) {
    }

    public function totalWeightIn(): Decimal
    {
        return $this->sum(static fn (GoldStatementRow $r): Decimal => $r->weightIn);
    }

    public function totalWeightOut(): Decimal
    {
        return $this->sum(static fn (GoldStatementRow $r): Decimal => $r->weightOut);
    }

    public function totalFineIn(): Decimal
    {
        return $this->sum(static fn (GoldStatementRow $r): Decimal => $r->fineIn);
    }

    public function totalFineOut(): Decimal
    {
        return $this->sum(static fn (GoldStatementRow $r): Decimal => $r->fineOut);
    }

    /** Net weight after the last row (the opening weight when there are no rows). */
    public function closingWeight(): Decimal
    {
        return $this->rows === [] ? $this->openingWeight : $this->rows[array_key_last($this->rows)]->balanceWeight;
    }

    /** Net fine weight after the last row (the opening fine weight when there are no rows). */
    public function closingFine(): Decimal
    {
        return $this->rows === [] ? $this->openingFine : $this->rows[array_key_last($this->rows)]->balanceFine;
    }

    /** @param callable(GoldStatementRow): Decimal $pick */
    private function sum(callable $pick): Decimal
    {
        $total = Decimal::zero();
        foreach ($this->rows as $row) {
            $total = $total->add($pick($row));
        }

        return $total;
    }
}
