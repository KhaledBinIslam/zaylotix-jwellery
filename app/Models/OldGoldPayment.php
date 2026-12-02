<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** How the shop paid the customer for a purchase of old gold. Immutable. */
class OldGoldPayment extends Model
{
    public const UPDATED_AT = null;

    public const METHODS = ['cash', 'bank', 'cheque', 'bkash', 'nagad'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Old-gold payments are immutable.'));
        static::deleting(fn () => throw new LogicException('Old-gold payments cannot be deleted.'));
    }
}
