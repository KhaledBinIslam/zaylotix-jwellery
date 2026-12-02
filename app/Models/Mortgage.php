<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use App\Support\Mortgage\MortgageService;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A gold mortgage ("bondhok") loan. `shop_id` = the OPENING BRANCH; reads are fenced to the current business.
 *
 * Holds only the OPENING terms and the policy snapshot. Balances, current maturity and status-by-date are never stored:
 * they come from App\Support\Mortgage\MortgageAccount replaying the append-only mortgage_events (MortgageService).
 * IMMUTABLE except MortgageService attaching the opening journal once and closing it once (database trigger as well).
 */
class Mortgage extends Model
{
    use BelongsToBusiness;

    public const ACTIVE = 'active';

    public const REDEEMED = 'redeemed';

    public const FORFEITED = 'forfeited';

    public const CANCELLED = 'cancelled';

    public const CLOSE_COLUMNS = ['status', 'closed_on', 'closed_by', 'close_reason', 'updated_at'];

    protected $fillable = [
        'shop_id', 'business_id', 'number', 'client_uuid', 'party_id', 'start_date', 'maturity_date', 'principal',
        'interest_method', 'monthly_rate_percent', 'fixed_monthly_amount', 'day_count', 'allocation', 'capitalization',
        'minimum_charge_days', 'grace_days', 'rounding_scale', 'rounding_mode', 'disbursed_via', 'agreement_text', 'receipt_text',
        'notes', 'status', 'journal_id', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d',
            'maturity_date' => 'date:Y-m-d',
            'closed_on' => 'date:Y-m-d',
            'principal' => 'decimal:2',
            'fixed_monthly_amount' => 'decimal:2',
            'monthly_rate_percent' => 'decimal:4',
            'minimum_charge_days' => 'integer',
            'grace_days' => 'integer',
            'rounding_scale' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Mortgage $m) {
            $allowed = $m->getOriginal('journal_id') === null ? ['journal_id', 'updated_at'] : self::CLOSE_COLUMNS;
            if (! MortgageService::writing() || array_diff(array_keys($m->getDirty()), $allowed) !== []) {
                throw new LogicException('A mortgage is immutable: only MortgageService may attach its journal once or close it.');
            }
        });
        static::deleting(function () {
            throw new LogicException('A mortgage can never be deleted; cancel it instead.');
        });
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    public function items()
    {
        return $this->hasMany(MortgageItem::class)->orderBy('id');
    }

    public function events()
    {
        return $this->hasMany(MortgageEvent::class)->orderBy('seq');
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
