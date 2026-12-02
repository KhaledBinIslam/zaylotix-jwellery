<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One stored row: a karigar wage earned (accrual) or paid (payment) on a work order. Append-only (database triggers refuse update/delete even for raw SQL); written only by KarigarService. */
class KarigarWageEntry extends Model
{
    use BelongsToBusiness;

    public const UPDATED_AT = null;

    protected $fillable = ['work_order_id', 'shop_id', 'business_id', 'party_id', 'kind', 'entry_date', 'amount', 'basis', 'method', 'reference', 'client_uuid', 'journal_id', 'created_by'];

    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d', 'amount' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('KarigarWageEntry rows are append-only.'));
        static::deleting(fn () => throw new LogicException('KarigarWageEntry rows can never be deleted.'));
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
