<?php

namespace App\Models\Concerns;

use LogicException;

/**
 * Ledger rows are written only by App\Support\Ledger\LedgerService (with the query builder, inside its posting
 * transaction) and never changed afterwards. Through Eloquent every write is refused; the database triggers
 * refuse UPDATE/DELETE from every other code path as well.
 */
trait ReadOnlyLedgerRow
{
    public static function bootReadOnlyLedgerRow(): void
    {
        static::creating(function () {
            throw new LogicException(static::class.' rows are created only by App\Support\Ledger\LedgerService::post().');
        });
        static::updating(function () {
            throw new LogicException(static::class.' rows are immutable: post a reversal instead of editing.');
        });
        static::deleting(function () {
            throw new LogicException(static::class.' rows are immutable: post a reversal instead of deleting.');
        });
    }
}
