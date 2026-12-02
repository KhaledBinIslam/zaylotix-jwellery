<?php

namespace App\Support\Inventory;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Per-business tag numbers: prefix + a 6-digit zero-padded counter. The counter row is locked FOR UPDATE and bumped
 * inside the transaction that creates the item, so a rolled-back receive hands the same number out again — unique and gapless.
 */
final class TagNumbers
{
    public const PAD = 6;

    public static function format(int $number, string $prefix = ''): string
    {
        return $prefix.str_pad((string) $number, self::PAD, '0', STR_PAD_LEFT);
    }

    /** Next number for the business. MUST run inside the caller's transaction. */
    public static function nextNumber(int $businessId): int
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Tag numbers must be allocated inside the transaction that creates the item.');
        }

        DB::table('item_tag_counters')->insertOrIgnore(['business_id' => $businessId, 'last_number' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $row = DB::table('item_tag_counters')->where('business_id', $businessId)->lockForUpdate()->first();
        $next = ((int) $row->last_number) + 1;
        DB::table('item_tag_counters')->where('business_id', $businessId)->update(['last_number' => $next, 'updated_at' => now()]);

        return $next;
    }

    /** Informational only (not reserved): what the next tag would look like. */
    public static function preview(int $businessId, string $prefix = ''): string
    {
        $last = (int) DB::table('item_tag_counters')->where('business_id', $businessId)->value('last_number');

        return self::format($last + 1, $prefix);
    }
}
