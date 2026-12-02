<?php

namespace App\Models\Concerns;

use App\Models\Scopes\BusinessScope;
use App\Support\Tenancy;
use LogicException;

/**
 * For data shared by every branch of ONE jewellery business (customers, ledgers, rates, purities, accounts …).
 *
 * Reads are scoped to every shop row of the current business (BusinessScope — fail-closed: with no resolvable
 * tenant the query matches nothing). Writes are stamped with the acting shop's id, or with the BUSINESS ROOT's id
 * when the model sets `protected static bool $stampsBusinessRoot = true` (use that for reference data that
 * belongs to the business itself rather than to a branch: purities, chart of accounts …).
 *
 * A model without a resolvable tenant refuses to be created rather than inventing a shop_id.
 */
trait BelongsToBusiness
{
    public static function bootBelongsToBusiness(): void
    {
        static::addGlobalScope(new BusinessScope);

        static::creating(function ($model) {
            if (! empty($model->shop_id)) {
                return;
            }

            $shop = Tenancy::shop();
            if (! $shop) {
                throw new LogicException(static::class.' cannot be created without a tenant (no shop resolved).');
            }

            $model->shop_id = (property_exists(static::class, 'stampsBusinessRoot') && static::$stampsBusinessRoot)
                ? $shop->businessRootId()
                : $shop->id;
        });
    }

    public function scopeForBranch($query, ?int $shopId)
    {
        return $shopId === null ? $query : $query->where($this->qualifyColumn('shop_id'), $shopId);
    }
}
