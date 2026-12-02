<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One piece of old gold: a SNAPSHOT of its weights, purity, rate and valuation. Immutable; read through its transaction. */
class OldGoldLine extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'gross_weight' => 'decimal:5', 'stone_weight' => 'decimal:5', 'net_weight' => 'decimal:5', 'fine_weight' => 'decimal:5',
            'fineness' => 'decimal:10', 'rate_per_bhori' => 'decimal:2', 'deduction_percent' => 'decimal:4',
            'gross_value' => 'decimal:2', 'deduction_amount' => 'decimal:2', 'value' => 'decimal:2', 'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Old-gold lines are immutable.'));
        static::deleting(fn () => throw new LogicException('Old-gold lines cannot be deleted.'));
    }

    public function transaction()
    {
        return $this->belongsTo(OldGoldTransaction::class, 'old_gold_transaction_id');
    }
}
