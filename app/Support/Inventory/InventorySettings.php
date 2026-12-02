<?php

namespace App\Support\Inventory;

use App\Models\Shop;
use App\Support\Tenancy;

/**
 * Per-business inventory settings (a branch reads its main shop's):
 *   inventory.tag_prefix              text before every new tag number (default none)
 *   inventory.require_adjust_approval true (default) = a correction needs a DIFFERENT person, even for the owner;
 *                                     false = the owner may approve their own request (staff never can)
 */
final class InventorySettings
{
    public const PREFIX_PATTERN = '/^[A-Za-z0-9._-]{0,12}$/';

    public static function tagPrefix(?Shop $shop = null): string
    {
        $shop ??= Tenancy::shop();
        $prefix = $shop?->setting('inventory.tag_prefix', '');

        return is_scalar($prefix) ? trim((string) $prefix) : '';
    }

    public static function requireAdjustApproval(?Shop $shop = null): bool
    {
        $shop ??= Tenancy::shop();
        $value = $shop?->setting('inventory.require_adjust_approval', true);

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    }
}
