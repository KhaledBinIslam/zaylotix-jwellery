<?php

namespace App\Console\Commands;

use App\Support\Ledger\LedgerVerifier;
use Illuminate\Console\Command;

/**
 * Recomputes every ledger invariant from the stored rows with raw SQL (not the accounting library): balance per
 * journal (money and fine gold), no orphaned line, contiguous numbering, valid tenancy and exact reversals.
 * Exit code 0 = intact, 1 = damage found (each problem printed precisely).
 */
class VerifyLedger extends Command
{
    protected $signature = 'zaylotix:ledger:verify {--business= : Verify only this business (main shop id)}';

    protected $description = 'Verify that the stored journals still balance, are numbered without gaps and reverse exactly.';

    public function handle(): int
    {
        $business = $this->option('business');
        if ($business !== null && preg_match('/^[1-9][0-9]*$/', (string) $business) !== 1) {
            $this->error('--business must be a main shop id (a positive integer).');

            return self::FAILURE;
        }

        $result = LedgerVerifier::verify($business === null ? null : (int) $business);
        $c = $result['counts'];

        foreach ($result['failures'] as $failure) {
            $this->error($failure);
        }

        $summary = "{$c['businesses']} business(es), {$c['journals']} journal(s), {$c['money_lines']} money line(s), {$c['gold_lines']} gold line(s), {$c['reversals']} reversal(s) checked.";

        if (! $result['ok']) {
            $this->error(count($result['failures']).' ledger problem(s) found. '.$summary);

            return self::FAILURE;
        }

        $this->info('Ledger intact: '.$summary);

        return self::SUCCESS;
    }
}
