<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusinessId;
use Illuminate\Database\Eloquent\Model;

/**
 * A request to move ONE item from one branch to another branch of the same business. pending → accepted | rejected |
 * cancelled, one way. See StockService::requestTransfer / acceptTransfer / rejectTransfer / cancelTransfer, and the
 * stock_transfers migration for what the database itself refuses (a transfer across businesses, an edited request, a
 * changed decision, a deletion).
 */
class StockTransfer extends Model
{
    use BelongsToBusinessId;

    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'business_id', 'from_shop_id', 'to_shop_id', 'item_id', 'status', 'requested_by', 'decided_by', 'decided_at', 'note', 'decision_note',
    ];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    /** The piece being moved — resolved across branches, because while in transit it belongs to neither list of stock. */
    public function item()
    {
        return $this->belongsTo(Item::class)->withoutGlobalScopes();
    }

    public function fromShop()
    {
        return $this->belongsTo(Shop::class, 'from_shop_id');
    }

    public function toShop()
    {
        return $this->belongsTo(Shop::class, 'to_shop_id');
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
