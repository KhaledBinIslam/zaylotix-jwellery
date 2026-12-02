<?php

namespace Tests\Feature\Audit;

use App\Models\ActivityLog;
use App\Models\Shop;
use App\Models\User;
use App\Support\Activity;
use App\Support\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * The audit trail must be append-only (DB triggers + model guard) and tamper-evident (hash chain).
 */
class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    private function business(string $phone = '01700000001'): array
    {
        $shop = Shop::create(['name' => "Shop {$phone}", 'phone' => $phone, 'status' => 'active', 'subscription_expiry' => now()->addYear()]);
        $owner = User::create(['shop_id' => $shop->id, 'name' => 'Owner', 'phone' => $phone, 'password' => 'Tr1ckyGold#Pass', 'role' => 'owner']);

        return [$shop, $owner];
    }

    private function log(string $action = 'rate.update', array $meta = []): ActivityLog
    {
        return Activity::log($action, "did {$action}", null, $meta, sensitive: true);
    }

    public function test_a_row_is_appended_with_a_hash_that_links_to_the_previous_row(): void
    {
        [$shop] = $this->business();
        Tenancy::set($shop->id);

        $first = $this->log('a');
        $second = $this->log('b');
        $third = $this->log('c');

        $this->assertNull($first->prev_hash, 'first row of a business has no predecessor');
        $this->assertSame(64, strlen($first->hash));
        $this->assertSame($first->hash, $second->prev_hash);
        $this->assertSame($second->hash, $third->prev_hash);
        $this->assertCount(3, array_unique([$first->hash, $second->hash, $third->hash]));
    }

    public function test_each_business_has_its_own_independent_chain(): void
    {
        [$a] = $this->business('01700000001');
        [$b] = $this->business('01700000002');

        Tenancy::set($a->id);
        $a1 = $this->log('x');
        Tenancy::set($b->id);
        $b1 = $this->log('x');
        Tenancy::set($a->id);
        $a2 = $this->log('y');

        $this->assertNull($b1->prev_hash, "business B's first row must not chain onto business A's rows");
        $this->assertSame($a1->hash, $a2->prev_hash);
        $this->assertNotSame($a1->hash, $b1->hash);
    }

    public function test_a_branch_logs_into_its_main_shops_chain(): void
    {
        [$main] = $this->business();
        $branch = Shop::create(['name' => 'Branch', 'phone' => '01700000009', 'parent_shop_id' => $main->id, 'status' => 'active']);

        Tenancy::set($main->id);
        $m1 = $this->log('main');
        Tenancy::set($branch->id);
        $b1 = $this->log('branch');

        $this->assertSame($main->id, (int) $b1->business_id);
        $this->assertSame($branch->id, (int) $b1->shop_id);
        $this->assertSame($m1->hash, $b1->prev_hash, 'one chain per business, not per branch');
    }

    public function test_metadata_is_preserved_exactly_and_sensitive_flag_is_stored(): void
    {
        [$shop] = $this->business();
        Tenancy::set($shop->id);

        $row = $this->log('rate.update', ['b' => 2, 'a' => ['y' => 1, 'x' => 'বাংলা'], 'amount' => '118000.50']);
        $fresh = ActivityLog::withoutGlobalScopes()->find($row->id);

        $this->assertTrue($fresh->sensitive);
        $this->assertSame('বাংলা', $fresh->meta['a']['x']);
        $this->assertSame('118000.50', $fresh->meta['amount']);
        $this->assertSame('{"a":{"x":"বাংলা","y":1},"amount":"118000.50","b":2}', DB::table('audit_logs')->where('id', $row->id)->value('meta'), 'canonical, key-sorted, unescaped');
    }

    public function test_logging_without_a_tenant_is_refused_rather_than_silently_dropped(): void
    {
        Tenancy::clear();

        $this->expectException(LogicException::class);
        Activity::log('orphan', 'no tenant');
    }

    // ------------------------------------------------------------------ immutability

    public function test_the_model_refuses_update_and_delete(): void
    {
        [$shop] = $this->business();
        Tenancy::set($shop->id);
        $row = $this->log();

        try {
            $row->forceFill(['description' => 'edited'])->save();
            $this->fail('update must be refused');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(LogicException::class);
        $row->delete();
    }

    public function test_the_database_itself_refuses_update_even_with_raw_sql(): void
    {
        [$shop] = $this->business();
        Tenancy::set($shop->id);
        $row = $this->log();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/append-only/i');
        DB::table('audit_logs')->where('id', $row->id)->update(['description' => 'edited behind the model\'s back']);
    }

    public function test_the_database_itself_refuses_delete_even_with_raw_sql(): void
    {
        [$shop] = $this->business();
        Tenancy::set($shop->id);
        $row = $this->log();

        try {
            DB::table('audit_logs')->where('id', $row->id)->delete();
            $this->fail('delete must be refused by the database trigger');
        } catch (QueryException $e) {
            $this->assertMatchesRegularExpression('/append-only/i', $e->getMessage());
        }

        $this->assertSame(1, DB::table('audit_logs')->where('id', $row->id)->count(), 'the row is still there');
    }

    public function test_a_business_with_audit_history_cannot_be_deleted(): void
    {
        [$shop] = $this->business();
        Tenancy::set($shop->id);
        $this->log();
        Tenancy::clear();

        $this->expectException(QueryException::class);
        DB::table('shops')->where('id', $shop->id)->delete();   // RESTRICT foreign key
    }

    // ------------------------------------------------------------------ tamper evidence

    public function test_verify_passes_on_an_untouched_chain(): void
    {
        [$a] = $this->business('01700000001');
        [$b] = $this->business('01700000002');
        foreach ([$a, $b, $a, $b, $a] as $i => $shop) {
            Tenancy::set($shop->id);
            $this->log("act{$i}", ['i' => $i]);
        }

        $this->artisan('zaylotix:audit:verify')->expectsOutputToContain('intact')->assertSuccessful();
    }

    public function test_verify_detects_an_altered_row(): void
    {
        [$shop] = $this->business();
        Tenancy::set($shop->id);
        $this->log('one');
        $victim = $this->log('two');
        $this->log('three');

        // an attacker with enough database privilege removes the trigger and edits a row
        DB::unprepared('DROP TRIGGER audit_logs_no_update');
        DB::table('audit_logs')->where('id', $victim->id)->update(['description' => 'quietly changed']);

        $this->artisan('zaylotix:audit:verify')->expectsOutputToContain('altered')->assertFailed();
    }

    public function test_verify_detects_a_removed_row(): void
    {
        [$shop] = $this->business();
        Tenancy::set($shop->id);
        $this->log('one');
        $victim = $this->log('two');
        $this->log('three');

        DB::unprepared('DROP TRIGGER audit_logs_no_delete');
        DB::table('audit_logs')->where('id', $victim->id)->delete();

        $this->artisan('zaylotix:audit:verify')->expectsOutputToContain('does not link')->assertFailed();
    }

    public function test_verify_detects_a_forged_row_with_a_recomputed_hash_in_the_middle_of_the_chain(): void
    {
        [$shop] = $this->business();
        Tenancy::set($shop->id);
        $first = $this->log('one');
        $second = $this->log('two');
        $this->log('three');

        // forge: rewrite row two AND recompute its own hash — the NEXT row's prev_hash no longer matches
        DB::unprepared('DROP TRIGGER audit_logs_no_update');
        $row = (array) DB::table('audit_logs')->where('id', $second->id)->first();
        $row['description'] = 'forged';
        $forgedHash = Activity::hashOf($row);
        DB::table('audit_logs')->where('id', $second->id)->update(['description' => 'forged', 'hash' => $forgedHash]);

        $this->assertSame($first->hash, $row['prev_hash']);
        $this->artisan('zaylotix:audit:verify')->assertFailed();
    }
}
