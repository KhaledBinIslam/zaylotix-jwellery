<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusinessId;
use App\Support\Ornaments\OrnamentService;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * The pieces of one ornament product held by one branch: `quantity` (never negative, CHECK) and `value`, the cost of
 * exactly those pieces (moving average). Written only by OrnamentService, always under a row lock.
 */
class OrnamentStock extends Model
{
    use BelongsToBusinessId;

    protected $fillable = ['business_id', 'shop_id', 'product_id', 'quantity', 'value'];

    protected $hidden = ['value'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'value' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::saving(function () {
            if (! OrnamentService::writing()) {
                throw new LogicException('Ornament stock can only be changed through OrnamentService.');
            }
        });
        static::deleting(fn () => throw new LogicException('Ornament stock rows are never deleted.'));
    }

    public function product()
    {
        return $this->belongsTo(OrnamentProduct::class, 'product_id');
    }
}
