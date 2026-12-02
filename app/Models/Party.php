<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use App\Support\Parties\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

/**
 * A customer, supplier (mahajan) and/or karigar of the business — one record, role flags. Shared by every branch
 * (stamped with the business root). Holds NO balances: those come from the ledger.
 *
 * `nid` is encrypted at rest and hidden from serialisation; never put it in a log, audit row or list payload.
 */
class Party extends Model
{
    use BelongsToBusiness;

    protected static bool $stampsBusinessRoot = true;

    /** Ledger party types that live in this table (employees/partners have their own records). */
    public const LEDGER_TYPES = ['customer', 'supplier', 'karigar'];

    /** [table, party column, optional party-type column] — every place that can hold history about a party. */
    private const REFERENCES = [
        ['journal_money_lines', 'party_id', 'party_type'],
        ['journal_gold_lines', 'party_id', 'party_type'],
        ['invoices', 'party_id', null],
        ['mortgages', 'party_id', null],
        ['old_gold_transactions', 'party_id', null],
        ['gold_issues', 'party_id', null],
        ['custom_orders', 'party_id', null],
    ];

    protected $fillable = [
        'name', 'name_en', 'phone', 'phone2', 'email', 'address', 'area', 'nid', 'birthday', 'anniversary', 'notes',
        'is_customer', 'is_supplier', 'is_karigar', 'is_active', 'credit_limit', 'created_by',
    ];

    protected $hidden = ['nid', 'phone_digits', 'shop_id', 'created_by'];

    protected function casts(): array
    {
        return [
            'nid' => 'encrypted',
            'birthday' => 'date:Y-m-d',
            'anniversary' => 'date:Y-m-d',
            'is_customer' => 'boolean',
            'is_supplier' => 'boolean',
            'is_karigar' => 'boolean',
            'is_active' => 'boolean',
            'credit_limit' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Party $party) {
            if (! $party->is_customer && ! $party->is_supplier && ! $party->is_karigar) {
                throw new LogicException('A party must hold at least one role (customer, supplier or karigar).');
            }
            // derived, so no code path can forget it
            $party->phone_digits = PhoneNumber::digits($party->phone);
        });
    }

    // ------------------------------------------------------------------ scopes

    public function scopeCustomers(Builder $q): Builder
    {
        return $q->where($q->qualifyColumn('is_customer'), true);
    }

    public function scopeSuppliers(Builder $q): Builder
    {
        return $q->where($q->qualifyColumn('is_supplier'), true);
    }

    public function scopeKarigars(Builder $q): Builder
    {
        return $q->where($q->qualifyColumn('is_karigar'), true);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where($q->qualifyColumn('is_active'), true);
    }

    /** Name (Bangla/English), area and — for a number-like query — phone digits (substring, so a suffix matches). */
    public function scopeSearch(Builder $q, string $term): Builder
    {
        $term = trim($term);
        if ($term === '') {
            return $q;
        }

        $like = fn (string $s) => '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($s)).'%';
        $grammar = $q->getQuery()->getGrammar();
        $col = fn (string $c) => $grammar->wrap($q->qualifyColumn($c));
        $digits = PhoneNumber::searchDigits($term);

        return $q->where(function (Builder $w) use ($term, $like, $col, $digits) {
            $pattern = $like($term);
            $w->whereRaw('LOWER('.$col('name').") LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw('LOWER('.$col('name_en').") LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw('LOWER('.$col('area').") LIKE ? ESCAPE '!'", [$pattern]);
            if ($digits !== null) {
                $w->orWhereRaw($col('phone_digits')." LIKE ? ESCAPE '!'", [$like($digits)]);
            }
        });
    }

    // ------------------------------------------------------------------ accessors

    /** "••••1234": only the last four characters of the NID; nothing at all for a very short value. */
    protected function maskedNid(): Attribute
    {
        return Attribute::get(function () {
            $nid = $this->nid;
            if ($nid === null || $nid === '') {
                return null;
            }

            return mb_strlen($nid) <= 4 ? '••••' : '••••'.mb_substr($nid, -4);
        });
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // ------------------------------------------------------------------ history

    /**
     * Which of $ids are referenced by a record in another module. Tables that do not exist yet are skipped. A table
     * that exists but lacks the expected column cannot be proven empty, so every id is treated as referenced
     * (fail closed: the party is deactivated, never deleted).
     *
     * @param  array<int,int|string>  $ids
     * @return array<int,int>
     */
    public static function idsWithHistory(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }

        $tables = array_map('strtolower', Schema::getTableListing(null, false));
        $found = [];

        foreach (self::REFERENCES as [$table, $column, $typeColumn]) {
            if (! in_array($table, $tables, true)) {
                continue;
            }
            $columns = array_map('strtolower', Schema::getColumnListing($table));
            if (! in_array($column, $columns, true) || ($typeColumn !== null && ! in_array($typeColumn, $columns, true))) {
                return $ids;
            }

            $query = DB::table($table)->whereIn($column, $ids);
            if ($typeColumn !== null) {
                $query->whereIn($typeColumn, self::LEDGER_TYPES);
            }
            foreach ($query->distinct()->pluck($column) as $id) {
                $found[(int) $id] = true;
            }
        }

        return array_keys($found);
    }

    /** True only when nothing anywhere refers to this party. Otherwise deactivate it instead. */
    public function canBeDeleted(): bool
    {
        return ! in_array((int) $this->getKey(), self::idsWithHistory([$this->getKey()]), true);
    }
}
