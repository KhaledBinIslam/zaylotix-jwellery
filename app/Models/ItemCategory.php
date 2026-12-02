<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/**
 * A jewellery category (ring, necklace, bangle …). Business-level reference data, stamped with the BUSINESS ROOT like
 * Purity: every branch of one business shares the list, no other business can see it. System categories (created by
 * CategoryCatalog) keep their code but the shop may rename or deactivate them; a category that items use is never
 * deleted (RESTRICT) — it is deactivated, which hides it from new items only.
 */
class ItemCategory extends Model
{
    use BelongsToBusiness;

    protected static bool $stampsBusinessRoot = true;

    public const METALS = ['gold', 'silver', 'other'];

    protected $fillable = ['shop_id', 'code', 'name_bn', 'name_en', 'metal', 'is_system', 'is_active', 'sort'];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function name(string $lang = 'bn'): string
    {
        return $lang === 'en' ? $this->name_en : $this->name_bn;
    }

    public function items()
    {
        return $this->hasMany(Item::class, 'category_id');
    }
}
