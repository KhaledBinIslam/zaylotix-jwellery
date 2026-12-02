<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;

/**
 * One line of the MONEY (BDT) ledger: an amount posted to one account, on one
 * side, optionally tagged with a party and a memo.
 *
 * A line that exists is a valid line - the constructor refuses
 *  - an account that is not a money account,
 *  - an amount that is zero or negative (direction is carried by the side),
 *  - an amount with more than two decimal places (paisa): the ledger is
 *    persisted at two decimals, so an unrounded amount could make a journal
 *    balance in memory but not in the database. Round explicitly before posting.
 *
 * A line has exactly ONE side, so "both debit and credit" can only arise when
 * reading ledger-style rows with two columns; use fromColumns() for those.
 */
final readonly class MoneyLine
{
    /** Decimal places of a BDT amount (poisha). */
    public const SCALE = 2;

    public ?string $memo;

    public function __construct(
        public AccountRef $account,
        public Side $side,
        public Decimal $amount,
        public ?PartyRef $party = null,
        ?string $memo = null,
    ) {
        if ($account->unit !== Unit::Money) {
            throw InvalidJournalException::wrongUnit($account, Unit::Money);
        }
        if (! $amount->isPositive()) {
            throw InvalidJournalException::nonPositive('Money amount', $amount, $account);
        }
        if ($amount->scale() > self::SCALE) {
            throw InvalidJournalException::tooPrecise('Money amount', $amount, self::SCALE, $account);
        }

        $this->memo = Guard::optionalText($memo);
    }

    /** @param string|int|Decimal $amount floats are rejected */
    public static function debit(AccountRef $account, mixed $amount, ?PartyRef $party = null, ?string $memo = null): self
    {
        return new self($account, Side::Debit, Decimal::of($amount), $party, $memo);
    }

    /** @param string|int|Decimal $amount floats are rejected */
    public static function credit(AccountRef $account, mixed $amount, ?PartyRef $party = null, ?string $memo = null): self
    {
        return new self($account, Side::Credit, Decimal::of($amount), $party, $memo);
    }

    /**
     * Build a line from a two-column ledger row (debit | credit), the shape most
     * databases and spreadsheets use. Exactly one column may be non-zero.
     */
    public static function fromColumns(AccountRef $account, mixed $debit, mixed $credit, ?PartyRef $party = null, ?string $memo = null): self
    {
        $d = Decimal::of($debit);
        $c = Decimal::of($credit);

        if ($d->isNegative()) {
            throw InvalidJournalException::nonPositive('Debit amount', $d, $account);
        }
        if ($c->isNegative()) {
            throw InvalidJournalException::nonPositive('Credit amount', $c, $account);
        }
        if ($d->isPositive() && $c->isPositive()) {
            throw InvalidJournalException::bothSides($account, $d, $c);
        }
        if ($d->isZero() && $c->isZero()) {
            throw InvalidJournalException::noAmount($account);
        }

        return $d->isPositive()
            ? self::debit($account, $d, $party, $memo)
            : self::credit($account, $c, $party, $memo);
    }

    /** The same line on the opposite side - the building block of a reversal. */
    public function mirrored(): self
    {
        return new self($this->account, $this->side->opposite(), $this->amount, $this->party, $this->memo);
    }

    /** +amount for a debit, -amount for a credit. */
    public function debitMinusCredit(): Decimal
    {
        return $this->side === Side::Debit ? $this->amount : $this->amount->neg();
    }

    /** Canonical text of everything that defines the line; used to compare lines exactly. */
    public function signature(): string
    {
        return (string) json_encode([
            $this->side->value,
            $this->account->key(),
            $this->amount->toString(),
            $this->party?->key(),
            $this->memo,
        ], JSON_UNESCAPED_UNICODE);
    }
}
