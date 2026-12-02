<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusinessId;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One row of the stock ledger. APPEND-ONLY: a movement is never edited or deleted — a mistake is corrected by a new
 * movement. Enforced three ways: here (Eloquent refuses), in the database (BEFORE UPDATE / DELETE triggers reject even
 * raw SQL), and by the absence of any update path in StockService.
 *
 * Weights are before/after SNAPSHOTS in grams (decimal strings); a null side means "not applicable" (the before side of
 * a `received` row). Rows are only created by StockService.
 */
class StockMovement extends Model
{
    use BelongsToBusinessId;

    public const UPDATED_AT = null;

    public const TYPES = ['received', 'adjustment', 'transfer_out', 'transfer_in', 'sold', 'returned', 'reserved', 'released', 'written_off'];

    protected $fillable = [
        'shop_id', 'business_id', 'item_id', 'type',
        'gross_before', 'gross_after', 'net_before', 'net_after', 'fine_before', 'fine_after',
        'status_before', 'status_after', 'reason', 'reference_type', 'reference_id', 'counterpart_shop_id',
        'created_by', 'approved_by', 'impersonator_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'gross_before' => 'decimal:5', 'gross_after' => 'decimal:5',
            'net_before' => 'decimal:5', 'net_after' => 'decimal:5',
            'fine_before' => 'decimal:5', 'fine_after' => 'decimal:5',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('The stock ledger is append-only: a movement cannot be updated.');
        });

        static::deleting(function () {
            throw new LogicException('The stock ledger is append-only: a movement cannot be deleted.');
        });
    }

    public function item()
    {
        return $this->belongsTo(Item::class)->withoutGlobalScopes();
    }

    public function branch()
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }

    public function counterpart()
    {
        return $this->belongsTo(Shop::class, 'counterpart_shop_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
