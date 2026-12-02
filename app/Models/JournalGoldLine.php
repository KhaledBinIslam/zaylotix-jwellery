<?php

namespace App\Models;

use App\Models\Concerns\ReadOnlyLedgerRow;
use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Model;

/** One gold line (grams, purity code) of a posted journal (table `journal_gold_lines`) — READ-ONLY, see Journal. */
class JournalGoldLine extends Model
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
