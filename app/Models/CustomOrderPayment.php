<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One stored row: an advance received on a custom order, or the refund at its cancellation. Append-only (database triggers refuse update/delete even for raw SQL); written only by OrderService. */
class CustomOrderPayment extends Model
{
    use BelongsToBusiness;

    public const UPDATED_AT = null;

    public const ADVANCE = 'advance';

    public const REFUND = 'refund';

    protected $fillable = ['custom_order_id', 'shop_id', 'business_id', 'party_id', 'kind', 'paid_on', 'method', 'amount', 'reference', 'client_uuid', 'journal_id', 'created_by'];

    protected function casts(): array
    {
        return ['paid_on' => 'date:Y-m-d', 'amount' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('CustomOrderPayment rows are append-only.'));
        static::deleting(fn () => throw new LogicException('CustomOrderPayment rows can never be deleted.'));
    }

    public function order()
    {
        return $this->belongsTo(CustomOrder::class, 'custom_order_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
