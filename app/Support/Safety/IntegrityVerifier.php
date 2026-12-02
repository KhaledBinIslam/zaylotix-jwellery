<?php

namespace App\Support\Safety;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Checks that every immutability trigger listed in config('zaylotix.immutable_triggers') still exists in the live
 * database. Read-only: it only reads the catalogue (sqlite_master / information_schema.TRIGGERS of the current schema).
 */
final class IntegrityVerifier
{
    /** @return array{ok: bool, failures: list<string>, counts: array{tables: int, triggers: int}} */
    public static function verify(): array
    {
        /** @var array<string, list<string>> $registry */
        $registry = (array) config('zaylotix.immutable_triggers', []);
        $present = self::presentTriggers();
        $failures = [];
        $triggers = 0;

        if ($registry === []) {
            $failures[] = 'The trigger registry config(zaylotix.immutable_triggers) is empty: nothing can be verified.';
        }
        foreach ($registry as $table => $names) {
            if (! Schema::hasTable($table)) {
                $failures[] = "Missing table {$table} (listed in the immutable-trigger registry).";

                continue;
            }
            foreach ((array) $names as $name) {
                $triggers++;
                $onTable = $present[strtolower((string) $name)] ?? null;
                if ($onTable === null) {
                    $failures[] = "Missing trigger {$name} on table {$table}: rows of {$table} are no longer protected by the database.";
                } elseif ($onTable !== strtolower($table)) {
                    $failures[] = "Trigger {$name} is on table {$onTable}, expected {$table}.";
                }
            }
        }

        return ['ok' => $failures === [], 'failures' => $failures, 'counts' => ['tables' => count($registry), 'triggers' => $triggers]];
    }

    /** @return array<string, string> lower-case trigger name => lower-case table name */
    private static function presentTriggers(): array
    {
        $driver = DB::connection()->getDriverName();
        $rows = match (true) {
            $driver === 'sqlite' => DB::select("SELECT name AS n, tbl_name AS t FROM sqlite_master WHERE type = 'trigger'"),
            in_array($driver, ['mysql', 'mariadb'], true) => DB::select('SELECT TRIGGER_NAME AS n, EVENT_OBJECT_TABLE AS t FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()'),
            default => [],
        };
        $out = [];
        foreach ($rows as $r) {
            $out[strtolower((string) $r->n)] = strtolower((string) $r->t);
        }

        return $out;
    }
}
