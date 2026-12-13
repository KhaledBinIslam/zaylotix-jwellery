<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One ornament line on an invoice: a SNAPSHOT (code, name, quantity, unit price, discount, VAT, total, unit cost) taken at
 * the moment of sale. Immutable (Eloquent refuses, and a trigger refuses raw SQL). Read only through its invoice.
 */
class InvoiceOrnamentLine extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $hidden = ['unit_cost', 'cost_total'];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer', 'unit_price' => 'decimal:2', 'subtotal' => 'decimal:2', 'line_discount' => 'decimal:2', 'taxable' => 'decimal:2',
            'tax' => 'decimal:2', 'line_total' => 'decimal:2', 'unit_cost' => 'decimal:2', 'cost_total' => 'decimal:2', 'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Invoice ornament lines are immutable.'));
        static::deleting(fn () => throw new LogicException('Invoice ornament lines cannot be deleted.'));
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }
}
