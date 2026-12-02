<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use App\Support\Gold\Purity as PurityValue;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A purity the business trades in (24K, 22K, 21K, 18K, "traditional", silver, or a custom one).
 *
 * Business-level reference data (stamped with the business root). `fineness` is the fraction of pure metal; it is
 * NULL until the shop configures it — the system never guesses the fineness of "traditional" gold or silver, and a
 * purity without a fineness cannot be used by the calculator or for fine-weight accounting.
 */
class Purity extends Model
{
    use BelongsToBusiness;

    protected static bool $stampsBusinessRoot = true;

    protected $fillable = ['shop_id', 'code', 'label_bn', 'label_en', 'metal', 'karat', 'fineness', 'is_system', 'is_active', 'sort'];

    protected function casts(): array
    {
        return [
            'karat' => 'decimal:2',
            'fineness' => 'decimal:10',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function isConfigured(): bool
    {
        return $this->fineness !== null;
    }

    public function label(string $lang = 'bn'): string
    {
        return $lang === 'en' ? $this->label_en : $this->label_bn;
    }

    /** The pricing library's value object. Throws if the shop has not set a fineness yet. */
    public function toValue(): PurityValue
    {
        if (! $this->isConfigured()) {
            throw new LogicException("Purity {$this->code} has no fineness configured yet.");
        }

        if ($this->metal === 'silver') {
            return PurityValue::silver($this->fineness, $this->code, $this->label_en);
        }

        // a standard karat purity keeps its exact karat/24 definition; anything the shop adjusted is custom
        if ($this->karat !== null && PurityValue::karat($this->karat)->fineness->eq($this->fineness)) {
            return PurityValue::karat($this->karat, $this->label_en);
        }

        return PurityValue::custom($this->code, $this->fineness, $this->label_en, 'gold');
    }

    public function rates()
    {
        return $this->hasMany(GoldRate::class);
    }
}
