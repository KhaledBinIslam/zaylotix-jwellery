<?php

namespace App\Console\Commands;

use App\Support\AuditChain;
use Illuminate\Console\Command;

/**
 * Re-computes every business's audit hash chain and reports the first broken link.
 *
 * An operator tool: it checks that no row was edited, removed or inserted out of order. Exit code 0 = every
 * chain intact, 1 = tampering or corruption detected.
 */
class VerifyAuditChain extends Command
{
    protected $signature = 'zaylotix:audit:verify {--business= : Verify only this business (main shop id)}';

    protected $description = 'Verify the tamper-evident hash chain of the audit log.';

    public function handle(): int
    {
        $businesses = AuditChain::businesses($this->option('business') ? (int) $this->option('business') : null);

        if ($businesses === []) {
            $this->info('Audit log is empty — nothing to verify.');

            return self::SUCCESS;
        }

        $broken = 0;
        $total = 0;

        foreach ($businesses as $businessId) {
            $result = AuditChain::verifyBusiness($businessId);
            $total += $result['checked'];

            if (! $result['ok']) {
                $broken++;
                $this->error("business {$businessId}: row #{$result['broken_id']} {$result['reason']}.");
            }
        }

        if ($broken > 0) {
            $this->error("{$broken} of ".count($businesses).' business chain(s) FAILED verification.');

            return self::FAILURE;
        }

        $this->info('All '.count($businesses)." business chain(s) intact ({$total} rows verified).");

        return self::SUCCESS;
    }
}
