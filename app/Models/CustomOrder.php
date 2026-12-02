<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use App\Support\Orders\OrderService;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A custom order taken from a customer. `shop_id` = the branch; reads are fenced to the current business. The design,
 * desired purity, weight range and the gold-value estimate are snapshotted at creation. Advances and the refund are
 * CustomOrderPayment rows; what is still held comes from those rows (OrderService::outstandingAdvance).
 * IMMUTABLE except OrderService moving it one way: open -> ready -> delivered, open -> cancelled (database trigger as well).
 */
class CustomOrder extends Model
{
    use BelongsToBusiness;

    public const OPEN = 'open';

    public const READY = 'ready';

    public const DELIVERED = 'delivered';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::OPEN, self::READY, self::DELIVERED, self::CANCELLED];

    public const TRANSITION_COLUMNS = ['status', 'ready_on', 'ready_by', 'invoice_id', 'advance_applied', 'delivered_on', 'delivered_by',
        'cancel_journal_id', 'closed_on', 'closed_by', 'close_reason', 'updated_at'];

    protected $fillable = [
        'shop_id', 'business_id', 'number', 'client_uuid', 'party_id', 'description', 'design_notes', 'order_date', 'promised_date',
        'purity_id', 'purity_code', 'weight_min', 'weight_max', 'rate_id', 'rate_per_bhori', 'estimate_min', 'estimate_max',
        'photos', 'work_order_id', 'status', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'order_date' => 'date:Y-m-d',
            'promised_date' => 'date:Y-m-d',
            'ready_on' => 'date:Y-m-d',
            'delivered_on' => 'date:Y-m-d',
            'closed_on' => 'date:Y-m-d',
            'weight_min' => 'decimal:5',
            'weight_max' => 'decimal:5',
            'rate_per_bhori' => 'decimal:2',
            'estimate_min' => 'decimal:2',
            'estimate_max' => 'decimal:2',
            'advance_applied' => 'decimal:2',
            'photos' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (CustomOrder $o) {
            if (! OrderService::writing() || array_diff(array_keys($o->getDirty()), self::TRANSITION_COLUMNS) !== []) {
                throw new LogicException('A custom order is immutable: only OrderService may move its status.');
            }
        });
        static::deleting(function () {
            throw new LogicException('A custom order can never be deleted; cancel it instead.');
        });
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    public function payments()
    {
        return $this->hasMany(CustomOrderPayment::class)->orderBy('id');
    }

    public function party()
    {
        return $this->belongsTo(Party::class);
    }

    public function branch()
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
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
