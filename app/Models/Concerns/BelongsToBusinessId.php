<?php

namespace App\Models\Concerns;

use App\Models\Scopes\BusinessIdScope;
use App\Support\Tenancy;
use LogicException;

/**
 * For records keyed by `business_id` (the business root): stock movements, stock adjustments, stock transfers.
 *
 * Reads are fenced to the current business (BusinessIdScope, fail-closed). A new row is stamped with the acting
 * shop's business root; a model with no resolvable tenant refuses to be created rather than inventing one.
 */
trait BelongsToBusinessId
{
    public static function bootBelongsToBusinessId(): void
    {
        static::addGlobalScope(new BusinessIdScope);

        static::creating(function ($model) {
            if (! empty($model->business_id)) {
                return;
            }

            $shop = Tenancy::shop();
            if (! $shop) {
                throw new LogicException(static::class.' cannot be created without a tenant (no shop resolved).');
            }

            $model->business_id = $shop->businessRootId();
        });
    }
}
