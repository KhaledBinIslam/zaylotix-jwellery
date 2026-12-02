<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Verifies the tamper-evident hash chain of the audit log (see ActivityLog / Activity::log).
 *
 * Reads the table directly with NO tenant scope: callers decide which business to check. Returns plain data so
 * both the artisan command (all businesses) and the owner-facing audit page (their own business) share one
 * implementation.
 */
class AuditChain
{
    /**
     * @return array{ok: bool, checked: int, broken_id: int|null, reason: string|null}
     */
    public static function verifyBusiness(int $businessId): array
    {
        $prev = null;
        $checked = 0;

        foreach (DB::table('audit_logs')->where('business_id', $businessId)->orderBy('id')->cursor() as $r) {
            $row = (array) $r;
            $checked++;

            if (($row['prev_hash'] ?? null) !== $prev) {
                return ['ok' => false, 'checked' => $checked, 'broken_id' => (int) $row['id'],
                    'reason' => 'does not link to the previous row (a row was removed, inserted or reordered)'];
            }

            if (Activity::hashOf($row) !== $row['hash']) {
                return ['ok' => false, 'checked' => $checked, 'broken_id' => (int) $row['id'],
                    'reason' => 'content does not match its hash (the row was altered)'];
            }

            $prev = $row['hash'];
        }

        return ['ok' => true, 'checked' => $checked, 'broken_id' => null, 'reason' => null];
    }

    /** @return list<int> every business that has at least one audit row */
    public static function businesses(?int $only = null): array
    {
        return DB::table('audit_logs')
            ->when($only, fn ($q, $id) => $q->where('business_id', $id))
            ->distinct()->orderBy('business_id')->pluck('business_id')->map(fn ($id) => (int) $id)->all();
    }
}
