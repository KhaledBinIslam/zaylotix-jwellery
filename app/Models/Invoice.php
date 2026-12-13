<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use App\Support\Sales\InvoiceService;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A posted sales invoice. `shop_id` = the ISSUING BRANCH (not root-stamped); reads are fenced to the current business.
 *
 * IMMUTABLE: never deleted; the only change allowed is InvoiceService::cancel() setting the one-way cancel columns
 * (the database trigger refuses everything else, even raw SQL). Every amount is an exact decimal string.
 */
class Invoice extends Model
{
    use BelongsToBusiness;

    public const POSTED = 'posted';

    public const CANCELLED = 'cancelled';

    public const CANCEL_COLUMNS = ['status', 'cancel_journal_id', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'updated_at'];

    protected $fillable = [
        'shop_id', 'business_id', 'number', 'client_uuid', 'issue_date', 'party_id', 'status',
        'subtotal', 'discount_total', 'tax_total', 'round_off', 'grand_total', 'paid_total', 'due_total',
        'journal_id', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'issue_date' => 'date:Y-m-d',
            'subtotal' => 'decimal:2', 'discount_total' => 'decimal:2', 'tax_total' => 'decimal:2', 'round_off' => 'decimal:2',
            'grand_total' => 'decimal:2', 'paid_total' => 'decimal:2', 'due_total' => 'decimal:2',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Invoice $invoice) {
            $allowed = $invoice->getOriginal('journal_id') === null ? ['journal_id', 'updated_at'] : self::CANCEL_COLUMNS;
            if (! InvoiceService::writing() || array_diff(array_keys($invoice->getDirty()), $allowed) !== []) {
                throw new LogicException('An invoice is immutable: only InvoiceService may attach its journal once or cancel it.');
            }
        });
        static::deleting(function () {
            throw new LogicException('An invoice can never be deleted; cancel it instead.');
        });
    }

    public function isCancelled(): bool
    {
        return $this->status === self::CANCELLED;
    }

    public function lines()
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('id');
    }

    /** Ornament lines (docs/jewellery/15_ORNAMENTS.md); empty for a gold-only invoice. */
    public function ornamentLines()
    {
        return $this->hasMany(InvoiceOrnamentLine::class)->orderBy('id');
    }

    public function payments()
    {
        return $this->hasMany(InvoicePayment::class)->orderBy('id');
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

    public function canceller()
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
