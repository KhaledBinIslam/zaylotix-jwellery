<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One payment received on an invoice (immutable; read only through its invoice, which carries the business fence). */
class InvoicePayment extends Model
{
    public const UPDATED_AT = null;

    public const METHODS = ['cash', 'bank', 'card', 'cheque', 'bkash', 'nagad', 'advance'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Invoice payments are immutable.'));
        static::deleting(fn () => throw new LogicException('Invoice payments cannot be deleted.'));
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }
}
