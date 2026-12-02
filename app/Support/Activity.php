<?php

namespace App\Support;

use App\Models\ActivityLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Appends one row to the tenant audit trail — called from the point of the action itself
 * (rate change, stock adjustment, discount, cancellation, mortgage edit, staff change …), never a
 * separate step a caller must remember to wire up.
 *
 * The row joins a per-business SHA-256 hash chain: hash = H(prev_hash | row content). The previous
 * hash is read under a row lock inside a transaction, so concurrent writers on the same business
 * serialise and can never fork the chain. See ActivityLog and the audit_logs migration for the
 * full immutability story, and `zaylotix:audit:verify` to re-check a chain.
 *
 * Pass $sensitive = true for the actions the brief requires authorization for (rate changes,
 * stock/weight adjustments, mortgage edits, discounts, cancellations, ledger adjustments,
 * financial corrections) so they can be filtered and reviewed together.
 */
class Activity
{
    public static function log(string $action, string $description, ?Model $subject = null, array $meta = [], bool $sensitive = false): ActivityLog
    {
        $shop = Tenancy::shop();
        if (! $shop) {
            throw new LogicException("Audit logging needs a tenant (action '{$action}'); set one with Tenancy::set() in console/queue contexts.");
        }

        // the acting user is whichever guard authenticated this request (web session or API token)
        $user = Auth::guard('web')->user() ?? Auth::guard('sanctum')->user();
        $request = app()->bound('request') ? request() : null;

        $row = [
            'business_id' => $shop->businessRootId(),
            'shop_id' => $shop->id,
            'user_id' => $user?->id,
            'impersonator_admin_id' => $request && $request->hasSession() ? $request->session()->get('impersonating_admin_id') : null,
            'action' => $action,
            'subject_type' => $subject ? $subject::class : null,
            'subject_id' => $subject?->getKey(),
            'description' => mb_substr($description, 0, 255),
            'meta' => $meta ?: null,
            'sensitive' => $sensitive,
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) ?: null : null,
            'created_at' => now()->format('Y-m-d H:i:s.u'),
        ];

        return DB::transaction(function () use ($row) {
            $prev = DB::table('audit_logs')->where('business_id', $row['business_id'])
                ->orderByDesc('id')->lockForUpdate()->value('hash');

            $row['prev_hash'] = $prev;
            $row['hash'] = self::hashOf($row);

            $insert = $row;
            $insert['meta'] = $row['meta'] === null ? null : self::canonicalJson($row['meta']);
            $id = DB::table('audit_logs')->insertGetId($insert);

            return ActivityLog::withoutGlobalScopes()->findOrFail($id);
        }, 3);
    }

    /** The exact content a row's hash covers. Used both when writing and when verifying a chain. */
    public static function hashOf(array $row): string
    {
        $meta = $row['meta'] ?? null;
        $metaString = $meta === null ? '' : (is_string($meta) ? $meta : self::canonicalJson($meta));

        return hash('sha256', implode("\x1f", [
            $row['prev_hash'] ?? '',
            $row['business_id'],
            $row['shop_id'],
            $row['user_id'] ?? '',
            $row['impersonator_admin_id'] ?? '',
            $row['action'],
            $row['subject_type'] ?? '',
            $row['subject_id'] ?? '',
            $row['description'],
            $metaString,
            ! empty($row['sensitive']) ? '1' : '0',
            $row['ip_address'] ?? '',
            $row['created_at'],
        ]));
    }

    /** Key-sorted, unescaped JSON so the same data always serialises to the same bytes. */
    private static function canonicalJson(array $data): string
    {
        $sort = function (&$value) use (&$sort) {
            if (is_array($value)) {
                ksort($value);
                array_walk($value, $sort);
            }
        };
        $sort($data);

        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
