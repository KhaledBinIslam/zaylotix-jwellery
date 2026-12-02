<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use App\Support\Karigar\KarigarService;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A job given to a karigar. `shop_id` = the branch; reads are fenced to the current business. Wage terms and the allowed
 * wastage % are snapshotted at creation. Gold still with the karigar, wastage and wages come from the child rows and the
 * ledger (KarigarService), never stored here except the wastage computed once at completion.
 * IMMUTABLE except KarigarService closing it once (database trigger as well).
 */
class WorkOrder extends Model
{
    use BelongsToBusiness;

    public const OPEN = 'open';

    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    public const WAGE_TYPES = ['per_gram', 'per_piece', 'fixed'];

    public const CLOSE_COLUMNS = ['status', 'wastage_weight', 'wastage_fine', 'wastage_over_limit', 'close_journal_id', 'closed_on', 'closed_by', 'close_reason', 'updated_at'];

    protected $fillable = [
        'shop_id', 'business_id', 'number', 'client_uuid', 'party_id', 'description', 'design', 'order_date', 'expected_return_date',
        'wage_type', 'wage_value', 'allowed_wastage_percent', 'notes', 'status', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'order_date' => 'date:Y-m-d',
            'expected_return_date' => 'date:Y-m-d',
            'closed_on' => 'date:Y-m-d',
            'wage_value' => 'decimal:2',
            'allowed_wastage_percent' => 'decimal:4',
            'wastage_weight' => 'decimal:5',
            'wastage_fine' => 'decimal:5',
            'wastage_over_limit' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (WorkOrder $w) {
            if (! KarigarService::writing() || array_diff(array_keys($w->getDirty()), self::CLOSE_COLUMNS) !== []) {
                throw new LogicException('A work order is immutable: only KarigarService may close it once.');
            }
        });
        static::deleting(function () {
            throw new LogicException('A work order can never be deleted; cancel it instead.');
        });
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    public function issues()
    {
        return $this->hasMany(GoldIssue::class)->orderBy('id');
    }

    public function receipts()
    {
        return $this->hasMany(GoldReceipt::class)->orderBy('id');
    }

    public function wages()
    {
        return $this->hasMany(KarigarWageEntry::class)->orderBy('id');
    }

    public function party()
    {
        return $this->belongsTo(Party::class);
    }

    public function branch()
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function closer()
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
