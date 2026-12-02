<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One stored row: gold handed to a karigar for a work order. Append-only (database triggers refuse update/delete even for raw SQL); written only by KarigarService. */
class GoldIssue extends Model
{
    use BelongsToBusiness;

    public const UPDATED_AT = null;

    protected $fillable = ['work_order_id', 'shop_id', 'business_id', 'party_id', 'client_uuid', 'issued_on', 'purity_id', 'purity_code', 'fineness', 'weight', 'fine', 'note', 'journal_id', 'created_by'];

    protected function casts(): array
    {
        return ['issued_on' => 'date:Y-m-d', 'weight' => 'decimal:5', 'fine' => 'decimal:5'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('GoldIssue rows are append-only.'));
        static::deleting(fn () => throw new LogicException('GoldIssue rows can never be deleted.'));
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
