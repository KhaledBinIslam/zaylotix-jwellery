<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use App\Support\OldGold\OldGoldService;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Old gold taken from a customer: bought for money (purchase) or taken as part-payment on an invoice (exchange).
 * `shop_id` = the ISSUING BRANCH; reads are fenced to the current business.
 *
 * IMMUTABLE: never deleted; the only changes allowed are attaching the journal once and the one-way cancellation, both
 * only through OldGoldService (the database trigger refuses everything else, even raw SQL).
 */
class OldGoldTransaction extends Model
{
    use BelongsToBusiness;

    public const PURCHASE = 'purchase';

    public const EXCHANGE = 'exchange';

    public const POSTED = 'posted';

    public const CANCELLED = 'cancelled';

    public const CANCEL_COLUMNS = ['status', 'cancel_journal_id', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'updated_at'];

    protected $fillable = [
        'shop_id', 'business_id', 'number', 'client_uuid', 'type', 'party_id', 'txn_date', 'status',
        'gross_value', 'deduction_total', 'total_value', 'paid_total', 'invoice_id', 'note', 'journal_id', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'txn_date' => 'date:Y-m-d',
            'gross_value' => 'decimal:2', 'deduction_total' => 'decimal:2', 'total_value' => 'decimal:2', 'paid_total' => 'decimal:2',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (OldGoldTransaction $t) {
            $allowed = $t->getOriginal('journal_id') === null ? ['journal_id', 'updated_at'] : self::CANCEL_COLUMNS;
            if (! OldGoldService::writing() || array_diff(array_keys($t->getDirty()), $allowed) !== []) {
                throw new LogicException('An old-gold transaction is immutable: only OldGoldService may attach its journal once or cancel it.');
            }
        });
        static::deleting(function () {
            throw new LogicException('An old-gold transaction can never be deleted; cancel it instead.');
        });
    }

    public function isCancelled(): bool
    {
        return $this->status === self::CANCELLED;
    }

    public function lines()
    {
        return $this->hasMany(OldGoldLine::class)->orderBy('id');
    }

    public function payments()
    {
        return $this->hasMany(OldGoldPayment::class)->orderBy('id');
    }

    public function party()
    {
        return $this->belongsTo(Party::class);
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function branch()
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function canceller()
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
