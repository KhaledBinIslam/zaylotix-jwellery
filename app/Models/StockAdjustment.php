<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusinessId;
use Illuminate\Database\Eloquent\Model;

/**
 * A request to correct an item's weight, purity or cost — the maker–checker record. The columns that describe the
 * request are frozen; the decision (pending → approved | rejected) is written once. Database triggers enforce both,
 * exactly as for GoldRate. See StockService::requestAdjustment / approveAdjustment / rejectAdjustment.
 *
 * A null proposed purity or cost means "unchanged". The proposed cost price is sensitive and is never copied into the
 * audit log.
 */
class StockAdjustment extends Model
{
    use BelongsToBusinessId;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    protected $fillable = [
        'business_id', 'shop_id', 'item_id', 'requested_by',
        'proposed_gross_weight', 'proposed_stone_weight', 'proposed_purity_id', 'proposed_cost_price', 'reason',
        'status', 'decided_by', 'decided_at', 'decision_note', 'movement_id',
    ];

    protected $hidden = ['proposed_cost_price'];

    protected function casts(): array
    {
        return [
            'proposed_gross_weight' => 'decimal:5',
            'proposed_stone_weight' => 'decimal:5',
            'proposed_cost_price' => 'decimal:2',
            'decided_at' => 'datetime',
        ];
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    public function item()
    {
        return $this->belongsTo(Item::class)->withoutGlobalScopes();
    }

    public function proposedPurity()
    {
        return $this->belongsTo(Purity::class, 'proposed_purity_id');
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function movement()
    {
        return $this->belongsTo(StockMovement::class, 'movement_id');
    }
}
