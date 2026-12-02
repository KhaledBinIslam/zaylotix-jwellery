<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One STORED event of a mortgage (append-only; triggers refuse update/delete even for raw SQL).
 * Not to be confused with the library interface App\Support\Mortgage\MortgageEvent: MortgageService turns the
 * library-relevant rows (payment, principal_increase, renewal, extension, redemption) back into library events.
 */
class MortgageEvent extends Model
{
    use BelongsToBusiness;

    public const UPDATED_AT = null;

    public const PAYMENT = 'payment';

    public const ACCRUAL = 'interest_accrual';

    public const RENEWAL = 'renewal';

    public const EXTENSION = 'extension';

    public const INCREASE = 'principal_increase';

    public const REDEMPTION = 'redemption';

    public const FORFEITURE = 'forfeiture';

    public const CANCELLATION = 'cancellation';

    protected $fillable = [
        'mortgage_id', 'shop_id', 'business_id', 'seq', 'type', 'event_date', 'amount', 'principal_part', 'interest_part',
        'new_maturity', 'interest_settled', 'allocation', 'method', 'reference', 'note', 'accrual_key', 'client_uuid',
        'journal_id', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'event_date' => 'date:Y-m-d',
            'new_maturity' => 'date:Y-m-d',
            'interest_settled' => 'boolean',
            'amount' => 'decimal:2',
            'principal_part' => 'decimal:2',
            'interest_part' => 'decimal:2',
            'seq' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Mortgage events are append-only.'));
        static::deleting(fn () => throw new LogicException('Mortgage events can never be deleted.'));
    }

    public function mortgage()
    {
        return $this->belongsTo(Mortgage::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
