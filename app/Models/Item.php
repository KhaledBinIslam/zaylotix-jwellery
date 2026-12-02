<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Support\Inventory\StockService;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One tagged piece of jewellery, held by exactly one BRANCH (`shop_id`; exact-shop TenantScope, fail-closed — an owner
 * who wants to see other branches asks for it explicitly through Tenancy::businessShopIds()).
 *
 * Weights are GRAMS stored as DECIMAL(16,5) and handed out as exact decimal strings. `fine_weight` is the pure-metal
 * weight SNAPSHOT taken when the item was received or last adjusted: editing a purity's fineness later never changes
 * stock that already exists.
 *
 * Nothing but App\Support\Inventory\StockService may create or change an item's weights, purity, cost, status or branch
 * (the model refuses, in addition to the database CHECKs and triggers): every such change leaves a stock movement and an
 * audit row, and weight/purity/cost changes go through the maker–checker adjustment flow. An item is never deleted.
 */
class Item extends Model
{
    use BelongsToTenant;

    public const IN_STOCK = 'in_stock';

    public const RESERVED = 'reserved';

    public const SOLD = 'sold';

    public const TRANSFERRING = 'transferring';

    public const WRITTEN_OFF = 'written_off';

    public const STATUSES = [self::IN_STOCK, self::RESERVED, self::SOLD, self::TRANSFERRING, self::WRITTEN_OFF];

    /** Stock the business still holds (sold and written-off pieces are history). */
    public const ON_HAND = [self::IN_STOCK, self::RESERVED, self::TRANSFERRING];

    /** Columns that only StockService may write. */
    public const PROTECTED_COLUMNS = [
        'business_id', 'shop_id', 'tag_no', 'gross_weight', 'stone_weight', 'net_weight', 'fine_weight',
        'purity_id', 'cost_price', 'status',
    ];

    protected $fillable = [
        'shop_id', 'business_id', 'tag_no', 'barcode', 'category_id', 'purity_id', 'name_bn', 'name_en', 'design_no',
        'gross_weight', 'stone_weight', 'net_weight', 'fine_weight',
        'making_type', 'making_value', 'wastage_type', 'wastage_value', 'stone_charge', 'cost_price',
        'supplier_party_id', 'status', 'notes', 'created_by',
    ];

    /** What the shop paid is never serialised by accident; a screen that may show it reads the attribute explicitly. */
    protected $hidden = ['cost_price'];

    protected function casts(): array
    {
        return [
            'gross_weight' => 'decimal:5',
            'stone_weight' => 'decimal:5',
            'net_weight' => 'decimal:5',
            'fine_weight' => 'decimal:5',
            'making_value' => 'decimal:5',
            'wastage_value' => 'decimal:5',
            'stone_charge' => 'decimal:2',
            'cost_price' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Item $item) {
            if (! StockService::writing()) {
                throw new LogicException('An item can only be created through StockService::receive().');
            }

            if (empty($item->business_id)) {
                $item->business_id = Tenancy::shop()?->businessRootId()
                    ?? throw new LogicException('An item cannot be created without a tenant (no shop resolved).');
            }
        });

        static::updating(function (Item $item) {
            if (! StockService::writing() && $item->isDirty(self::PROTECTED_COLUMNS)) {
                throw new LogicException('Weight, purity, cost, status and branch of an item can only change through StockService.');
            }
        });

        static::deleting(function () {
            throw new LogicException('An item is never deleted: write it off instead.');
        });
    }

    // ------------------------------------------------------------------ relations

    public function category()
    {
        return $this->belongsTo(ItemCategory::class, 'category_id');
    }

    public function purity()
    {
        return $this->belongsTo(Purity::class);
    }

    /** The branch currently holding the piece. */
    public function holder()
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function movements()
    {
        return $this->hasMany(StockMovement::class)->orderByDesc('id');
    }

    public function adjustments()
    {
        return $this->hasMany(StockAdjustment::class)->orderByDesc('id');
    }

    public function transfers()
    {
        return $this->hasMany(StockTransfer::class)->orderByDesc('id');
    }

    // ------------------------------------------------------------------ state

    public function isInStock(): bool
    {
        return $this->status === self::IN_STOCK;
    }

    /** Descriptive fields may be edited only while the piece is on the shelf (in stock or reserved). */
    public function isEditable(): bool
    {
        return in_array($this->status, [self::IN_STOCK, self::RESERVED], true);
    }

    /** Weight / purity / cost corrections are refused for a sold, in-transit or written-off piece. */
    public function isAdjustable(): bool
    {
        return in_array($this->status, [self::IN_STOCK, self::RESERVED], true);
    }
}
