<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusinessId;
use App\Support\Ornaments\OrnamentService;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One ornament in the business-wide catalogue (imitation / fashion / jorowa jewellery sold by the piece, no gold weight).
 * Stock is held per branch in ornament_stocks. Only App\Support\Ornaments\OrnamentService creates or changes a product.
 * Never deleted (it may carry history); deactivate it instead. docs/jewellery/15_ORNAMENTS.md
 */
class OrnamentProduct extends Model
{
    use BelongsToBusinessId;

    protected $fillable = ['business_id', 'code', 'barcode', 'name_bn', 'name_en', 'category', 'cost_price', 'sale_price', 'low_stock_level', 'is_active', 'created_by'];

    /** What the shop paid is never serialised by accident. */
    protected $hidden = ['cost_price'];

    protected function casts(): array
    {
        return ['cost_price' => 'decimal:2', 'sale_price' => 'decimal:2', 'low_stock_level' => 'integer', 'is_active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saving(function () {
            if (! OrnamentService::writing()) {
                throw new LogicException('An ornament product can only be written through OrnamentService.');
            }
        });
        static::deleting(fn () => throw new LogicException('Ornament products are never deleted; deactivate instead.'));
    }

    public function stocks()
    {
        return $this->hasMany(OrnamentStock::class, 'product_id');
    }
}
