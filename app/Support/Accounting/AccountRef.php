<?php

namespace App\Support\Accounting;

/**
 * A reference to a ledger account: just enough to post to it and to aggregate
 * by it. Persistence of accounts is somebody else's job.
 *
 * Ids are compared as strings (7 and "7" are the same account). Two refs with
 * the same id but a different type or unit are a data error and make the
 * aggregators throw LedgerIntegrityException instead of guessing a sign.
 */
final readonly class AccountRef
{
    public int|string $id;

    public string $code;

    public string $name;

    public function __construct(
        int|string $id,
        string $code,
        string $name,
        public AccountType $type,
        public Unit $unit,
    ) {
        $this->id = Guard::identifier($id, 'Account id');
        $this->code = Guard::text($code, 'Account code', 32);
        $this->name = Guard::text($name, 'Account name', 255);
    }

    /** Stable identity used for grouping. */
    public function key(): string
    {
        return (string) $this->id;
    }

    /** Same account (by id). */
    public function equals(self $other): bool
    {
        return $this->key() === $other->key();
    }

    /** Same id AND the same arithmetic-relevant attributes (type and unit). */
    public function isSameDefinition(self $other): bool
    {
        return $this->equals($other) && $this->type === $other->type && $this->unit === $other->unit;
    }

    /**
     * Guard used by the aggregators: the same id must always mean the same type and unit,
     * otherwise the sign of its balance would be a guess.
     *
     * @throws LedgerIntegrityException
     */
    public function assertSameDefinition(self $other): void
    {
        if (! $this->isSameDefinition($other)) {
            throw new LedgerIntegrityException(sprintf(
                'Account id %s is used with conflicting definitions: %s/%s (%s) vs %s/%s (%s).',
                $this->id,
                $this->type->value,
                $this->unit->value,
                $this->label(),
                $other->type->value,
                $other->unit->value,
                $other->label(),
            ));
        }
    }

    public function isMoney(): bool
    {
        return $this->unit === Unit::Money;
    }

    public function isGold(): bool
    {
        return $this->unit === Unit::Gold;
    }

    /** "1010 Cash in Hand" - for messages. */
    public function label(): string
    {
        return $this->code.' '.$this->name;
    }
}
