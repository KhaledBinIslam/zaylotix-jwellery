<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusinessId;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One row of the ornament stock ledger. APPEND-ONLY (Eloquent refuses; BEFORE UPDATE / DELETE triggers refuse raw SQL).
 * qty_delta is signed; value_delta is the signed cost that moved with it.
 */
class OrnamentMovement extends Model
{
    use BelongsToBusinessId;

    public const UPDATED_AT = null;

    public const TYPES = ['received', 'sold', 'returned', 'adjustment', 'transfer_out', 'transfer_in'];

    protected $fillable = [
        'business_id', 'shop_id', 'product_id', 'type', 'qty_delta', 'qty_after', 'unit_cost', 'value_delta', 'source', 'paid_with',
        'supplier_party_id', 'reason', 'reference_type', 'reference_id', 'counterpart_shop_id', 'journal_id', 'created_by',
    ];

    protected function casts(): array
    {
        return ['qty_delta' => 'integer', 'qty_after' => 'integer', 'unit_cost' => 'decimal:2', 'value_delta' => 'decimal:2', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The ornament stock ledger is append-only: a movement cannot be updated.'));
        static::deleting(fn () => throw new LogicException('The ornament stock ledger is append-only: a movement cannot be deleted.'));
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function branch()
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }
}
