<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One row of the tenant audit trail (table `audit_logs`) — APPEND-ONLY and tamper-evident.
 *
 * Immutability is enforced in three independent places:
 *   1. here — update/delete through Eloquent throws;
 *   2. in the database — BEFORE UPDATE/DELETE triggers reject any change, including raw SQL;
 *   3. cryptographically — every row's `hash` covers the previous row's hash within the same
 *      business, so any edit or removal breaks the chain (`php artisan zaylotix:audit:verify`).
 *
 * Rows are only ever created through App\Support\Activity::log() (which computes the hash chain
 * inside a transaction). There is deliberately no public way to fill the hash columns by hand.
 *
 * Visibility is BUSINESS-wide (BusinessScope): the owner sees every branch's activity.
 */
class ActivityLog extends Model
{
    protected $table = 'audit_logs';

    public $timestamps = false;

    /** No mass assignment: creation goes through Activity::log() with forceFill. */
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'sensitive' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new BusinessScope);

        static::updating(function () {
            throw new LogicException('The audit log is append-only: rows cannot be updated.');
        });

        static::deleting(function () {
            throw new LogicException('The audit log is append-only: rows cannot be deleted.');
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function shop()
    {
        return $this->belongsTo(Shop::class);
    }
}
