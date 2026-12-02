<?php

namespace Tests\Feature\Safety;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Gap 8: zaylotix:integrity:verify reports any missing immutability trigger listed in config('zaylotix.immutable_triggers'). */
class IntegrityVerifyCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_registry_covers_the_immutable_tables(): void
    {
        $reg = config('zaylotix.immutable_triggers');
        foreach (['stock_movements', 'invoices', 'invoice_lines', 'invoice_payments', 'old_gold_transactions', 'old_gold_lines', 'old_gold_payments',
            'mortgage_events', 'mortgage_items', 'work_orders', 'gold_issues', 'gold_receipts', 'karigar_wage_entries',
            'custom_order_payments', 'customer_messages', 'gold_rates', 'audit_logs'] as $t) {
            $this->assertNotEmpty($reg[$t] ?? [], "{$t} is not in the registry");
        }
    }

    public function test_intact_database_passes(): void
    {
        $this->artisan('zaylotix:integrity:verify')
            ->expectsOutputToContain('Integrity intact:')
            ->assertExitCode(0);
    }

    public function test_a_dropped_trigger_is_reported(): void
    {
        DB::unprepared('DROP TRIGGER stock_movements_no_update');
        DB::unprepared('DROP TRIGGER audit_logs_no_delete');

        $this->artisan('zaylotix:integrity:verify')
            ->expectsOutputToContain('Missing trigger stock_movements_no_update on table stock_movements')
            ->expectsOutputToContain('Missing trigger audit_logs_no_delete on table audit_logs')
            ->expectsOutputToContain('2 integrity problem(s) found.')
            ->assertExitCode(1);
    }
}
