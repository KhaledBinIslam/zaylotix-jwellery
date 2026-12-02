<?php

namespace App\Models\Scopes;

use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Fences a model whose table carries a `business_id` (the business ROOT shop id) to the current business — every
 * branch of it, never another business. Fail-closed like TenantScope / BusinessScope: with no resolvable tenant the
 * query matches nothing (business 0), so a console command or an admin-guard request can never read a business's rows
 * by accident.
 *
 * Used by tables that have no single owning `shop_id` (a transfer belongs to two branches) or whose natural key is the
 * business (stock movements, adjustments, transfers).
 */
class BusinessIdScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->qualifyColumn('business_id'), Tenancy::shop()?->businessRootId() ?? 0);
    }
}
