<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/**
 * One entry in the rate book — price of one BHORI of a purity. APPEND-ONLY: a rate is never edited or deleted (a
 * correction is a newer rate); only its decision (pending → approved/rejected) may change, once. Database triggers
 * enforce this; see the rate-tables migration. Invoices copy the rate they used, so history never re-prices.
 */
class GoldRate extends Model
{
    use BelongsToBusiness;

    protected $fillable = [
        'shop_id', 'purity_id', 'branch_id', 'rate_per_bhori', 'effective_at', 'source', 'source_url', 'note',
        'status', 'created_by', 'decided_by', 'decided_at', 'reject_reason',
    ];

    protected function casts(): array
    {
        return [
            'rate_per_bhori' => 'decimal:2',
            'effective_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function purity()
    {
        return $this->belongsTo(Purity::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function branch()
    {
        return $this->belongsTo(Shop::class, 'branch_id');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }
}
