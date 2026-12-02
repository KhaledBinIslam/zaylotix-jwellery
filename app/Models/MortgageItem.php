<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** A pledged piece of a mortgage: a snapshot (weights, purity code + fineness, appraisal). Immutable (also by trigger). */
class MortgageItem extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'mortgage_id', 'shop_id', 'description', 'purity_id', 'purity_code', 'fineness',
        'gross_weight', 'stone_weight', 'net_weight', 'fine_weight', 'appraised_value', 'photo_path',
    ];

    protected function casts(): array
    {
        return [
            'fineness' => 'decimal:10', 'appraised_value' => 'decimal:2',
            'gross_weight' => 'decimal:5', 'stone_weight' => 'decimal:5', 'net_weight' => 'decimal:5', 'fine_weight' => 'decimal:5',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Pledged items are immutable.'));
        static::deleting(fn () => throw new LogicException('Pledged items can never be deleted.'));
    }

    public function mortgage()
    {
        return $this->belongsTo(Mortgage::class);
    }
}
