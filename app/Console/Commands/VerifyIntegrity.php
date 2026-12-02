<?php

namespace App\Console\Commands;

use App\Support\Safety\IntegrityVerifier;
use Illuminate\Console\Command;

/**
 * Checks that every database-level immutability trigger in config('zaylotix.immutable_triggers') still exists
 * (stock movements, invoices, old gold, mortgages, karigar, custom orders, messages, rates, audit log, journals).
 * Read-only. Exit code 0 = intact, 1 = problem found (each one printed precisely) — same as zaylotix:ledger:verify.
 */
class VerifyIntegrity extends Command
{
    protected $signature = 'zaylotix:integrity:verify';

    protected $description = 'Verify that the immutability triggers of every append-only table are still in the database.';

    public function handle(): int
    {
        $result = IntegrityVerifier::verify();
        $c = $result['counts'];

        foreach ($result['failures'] as $failure) {
            $this->error($failure);
        }

        $summary = "{$c['tables']} table(s), {$c['triggers']} trigger(s) checked.";

        if (! $result['ok']) {
            $this->error(count($result['failures']).' integrity problem(s) found. '.$summary);

            return self::FAILURE;
        }

        $this->info('Integrity intact: '.$summary);

        return self::SUCCESS;
    }
}
