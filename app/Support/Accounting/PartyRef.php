<?php

namespace App\Support\Accounting;

/**
 * "Who is this line with": a customer, supplier, karigar, employee or partner.
 * The party tags a line so a sub-ledger statement can be produced per party.
 */
final readonly class PartyRef
{
    public int|string $id;

    public function __construct(public PartyType $type, int|string $id)
    {
        $this->id = Guard::identifier($id, 'Party id');
    }

    public static function customer(int|string $id): self
    {
        return new self(PartyType::Customer, $id);
    }

    public static function supplier(int|string $id): self
    {
        return new self(PartyType::Supplier, $id);
    }

    public static function karigar(int|string $id): self
    {
        return new self(PartyType::Karigar, $id);
    }

    public static function employee(int|string $id): self
    {
        return new self(PartyType::Employee, $id);
    }

    public static function partner(int|string $id): self
    {
        return new self(PartyType::Partner, $id);
    }

    /** "customer:12" */
    public function key(): string
    {
        return $this->type->value.':'.$this->id;
    }

    public function equals(self $other): bool
    {
        return $this->key() === $other->key();
    }
}
