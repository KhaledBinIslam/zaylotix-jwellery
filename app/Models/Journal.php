<?php

namespace App\Models;

use App\Models\Concerns\ReadOnlyLedgerRow;
use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Model;

/**
 * A posted journal header (table `journals`) — READ-ONLY.
 *
 * Rows are written only by App\Support\Ledger\LedgerService (query builder, inside the posting transaction) and
 * are never changed: creating, updating or deleting through Eloquent throws, and database triggers refuse UPDATE
 * and DELETE from any code path. To work with the books use LedgerService::find()/journals(), which return the
 * accounting library's PostedJournal. Visibility is business-wide (BusinessScope, fail-closed).
 */
class Journal extends Model
{
    use ReadOnlyLedgerRow;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['number' => 'integer'];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new BusinessScope);
    }

    public function moneyLines()
    {
        return $this->hasMany(JournalMoneyLine::class)->orderBy('id');
    }

    public function goldLines()
    {
        return $this->hasMany(JournalGoldLine::class)->orderBy('id');
    }

    public function reversalOf()
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function reversedBy()
    {
        return $this->hasOne(self::class, 'reversal_of_id');
    }

    public function branch()
    {
        return $this->belongsTo(Shop::class, 'branch_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
