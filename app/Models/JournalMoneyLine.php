<?php

namespace App\Models;

use App\Models\Concerns\ReadOnlyLedgerRow;
use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Model;

/** One BDT line of a posted journal (table `journal_money_lines`) — READ-ONLY, see Journal. */
class JournalMoneyLine extends Model
{
    use ReadOnlyLedgerRow;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::addGlobalScope(new BusinessScope);
    }

    public function journal()
    {
        return $this->belongsTo(Journal::class);
    }

    public function account()
    {
        return $this->belongsTo(Account::class);
    }
}
