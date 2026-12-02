<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One stored row: gold or finished work received back from a karigar. Append-only (database triggers refuse update/delete even for raw SQL); written only by KarigarService. */
class GoldReceipt extends Model
{
    use BelongsToBusiness;

    public const UPDATED_AT = null;

    protected $fillable = ['work_order_id', 'shop_id', 'business_id', 'party_id', 'client_uuid', 'line_no', 'received_on', 'kind', 'description', 'purity_id', 'purity_code', 'fineness', 'gross_weight', 'stone_weight', 'weight', 'fine', 'source_purity_code', 'source_fineness', 'source_weight', 'item_id', 'journal_id', 'created_by'];

    protected function casts(): array
    {
        return ['received_on' => 'date:Y-m-d', 'gross_weight' => 'decimal:5', 'stone_weight' => 'decimal:5', 'weight' => 'decimal:5', 'fine' => 'decimal:5', 'source_weight' => 'decimal:5', 'line_no' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('GoldReceipt rows are append-only.'));
        static::deleting(fn () => throw new LogicException('GoldReceipt rows can never be deleted.'));
    }

    public function workOrder()
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
