<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;
use InvalidArgumentException;

/**
 * A journal, or one of its lines, breaks an accounting rule.
 *
 * It is never "fixed up" or retried by the library: the caller has to post a
 * correct journal. Malformed primitives (a float amount, a blank idempotency
 * key ...) also surface as InvalidArgumentException, which this class extends.
 */
class InvalidJournalException extends InvalidArgumentException
{
    public static function because(string $message): self
    {
        return new self($message);
    }

    public static function empty(): self
    {
        return new self('A journal must contain at least one money line or one gold line; this one is empty.');
    }

    public static function tooFewLines(Unit $unit, int $count): self
    {
        return new self(sprintf(
            'A %s journal needs at least two lines (something must offset every line); got %d.',
            $unit->value,
            $count,
        ));
    }

    public static function wrongUnit(AccountRef $account, Unit $lineUnit): self
    {
        return new self(sprintf(
            'Account %s (id %s) belongs to the %s ledger and cannot be used on a %s line.',
            $account->label(),
            $account->id,
            $account->unit->value,
            $lineUnit->value,
        ));
    }

    public static function nonPositive(string $what, Decimal $value, AccountRef $account): self
    {
        return new self(sprintf(
            '%s for account %s must be greater than zero, got %s.',
            $what,
            $account->label(),
            $value->toString(),
        ));
    }

    public static function tooPrecise(string $what, Decimal $value, int $maxScale, AccountRef $account): self
    {
        return new self(sprintf(
            '%s for account %s has %d decimal places (%s); at most %d are allowed. Round it explicitly before posting.',
            $what,
            $account->label(),
            $value->scale(),
            $value->toString(),
            $maxScale,
        ));
    }

    public static function bothSides(AccountRef $account, Decimal $debit, Decimal $credit): self
    {
        return new self(sprintf(
            'A line cannot be both a debit and a credit (account %s: debit %s, credit %s).',
            $account->label(),
            $debit->toString(),
            $credit->toString(),
        ));
    }

    public static function noAmount(AccountRef $account): self
    {
        return new self(sprintf(
            'A line needs a debit or a credit amount greater than zero (account %s: both are zero).',
            $account->label(),
        ));
    }

    public static function noNetEffect(Unit $unit): self
    {
        return new self(sprintf(
            'The %s lines cancel out completely (every account/party nets to zero), so this journal would record nothing. '
            .'Check that the debit and credit accounts really are different, or net the lines before posting.',
            $unit->value,
        ));
    }
}
