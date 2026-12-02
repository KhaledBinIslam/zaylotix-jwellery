<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One sold piece on an invoice: a SNAPSHOT of the item, its rate and its full price breakdown at the moment of sale.
 * Immutable (Eloquent refuses, and a database trigger refuses even raw SQL). Read only through its invoice, which
 * carries the business fence. `wastage_value` is the wastage CONFIG (percent / grams); `wastage_value_amount` the taka.
 */
class InvoiceLine extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'gross_weight' => 'decimal:5', 'stone_weight' => 'decimal:5', 'net_weight' => 'decimal:5', 'fine_weight' => 'decimal:5',
            'fineness' => 'decimal:10', 'rate_per_bhori' => 'decimal:2', 'making_value' => 'decimal:5', 'wastage_value' => 'decimal:5',
            'gold_value' => 'decimal:2', 'wastage_value_amount' => 'decimal:2', 'making_charge' => 'decimal:2', 'stone_charge' => 'decimal:2',
            'line_discount' => 'decimal:2', 'taxable' => 'decimal:2', 'tax' => 'decimal:2', 'line_total' => 'decimal:2', 'cost_price' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Invoice lines are immutable.'));
        static::deleting(fn () => throw new LogicException('Invoice lines cannot be deleted.'));
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }
}
