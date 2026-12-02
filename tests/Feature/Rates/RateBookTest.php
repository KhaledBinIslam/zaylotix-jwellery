<?php

namespace Tests\Feature\Rates;

use App\Models\GoldRate;
use App\Models\Purity;
use App\Support\Gold\PurityCatalog;
use App\Support\Gold\RateBook;
use App\Support\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * Module 2 — the rate book. Rates are append-only; staff-entered rates need a DIFFERENT person's approval;
 * effective times only move forward; a branch can override; every decision is audited.
 */
class RateBookTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    private function enter(object $as, array $rates, array $extra = [])
    {
        return $this->actingAs($as, 'web')->post('/app/rates', array_merge(['rates' => $rates, 'source' => 'manual'], $extra));
    }

    private function business(array $shopAttrs = []): array
    {
        [$shop, $owner] = $this->createShopWithOwner($shopAttrs);
        $this->seedPurities($shop);

        return [$shop, $owner, $this->purityId($shop, '22K'), $this->purityId($shop, '21K')];
    }

    private function current(int $purityId, ?int $branchId = null): ?GoldRate
    {
        return RateBook::current(Purity::findOrFail($purityId), $branchId);
    }

    // ------------------------------------------------------------------ provisioning & defaults

    public function test_a_new_business_gets_the_standard_purities_and_no_rates(): void
    {
        [$shop] = $this->createShopWithOwner();
        $this->seedPurities($shop);
        $this->seedPurities($shop); // idempotent

        $codes = Purity::withoutGlobalScopes()->where('shop_id', $shop->id)->orderBy('sort')->pluck('code')->all();
        $this->assertSame(['24K', '22K', '21K', '18K', 'TRAD', 'SILVER'], $codes);
        $this->assertSame(0, GoldRate::withoutGlobalScopes()->count(), 'no rates exist until the shop enters them');

        $p = fn ($c) => Purity::withoutGlobalScopes()->where('shop_id', $shop->id)->where('code', $c)->first();
        $this->assertSame('0.9166666667', $p('22K')->fineness);
        $this->assertSame('0.8750000000', $p('21K')->fineness);
        $this->assertSame('0.7500000000', $p('18K')->fineness);
        // the system never guesses these two: inactive and unconfigured until the shop decides
        foreach (['TRAD', 'SILVER'] as $c) {
            $this->assertNull($p($c)->fineness);
            $this->assertFalse($p($c)->is_active);
        }
    }

    public function test_provisioning_a_shop_through_the_admin_path_installs_the_purities(): void
    {
        $shop = \App\Support\ShopProvisioner::provision(
            ['name' => 'Provisioned', 'phone' => '01712345678', 'lang' => 'bn', 'plan' => 'trial', 'status' => 'active', 'subscription_expiry' => now()->addMonth()],
            'Owner', '01712345678', null, 'Tr1ckyGold#Pass'
        );

        $this->assertSame(6, Purity::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
    }

    // ------------------------------------------------------------------ entering rates

    public function test_the_owner_enters_a_rate_and_it_is_in_force_immediately_and_audited(): void
    {
        [$shop, $owner, $p22] = $this->business();

        $this->enter($owner, [$p22 => '118000'])->assertRedirect()->assertSessionHasNoErrors();

        $rate = $this->current($p22);
        $this->assertNotNull($rate);
        $this->assertSame('118000.00', $rate->rate_per_bhori);
        $this->assertSame('approved', $rate->status);
        $this->assertSame($owner->id, $rate->created_by);

        $log = DB::table('audit_logs')->where('action', 'rate.submit')->first();
        $this->assertSame(1, (int) $log->sensitive);
        $this->assertSame('118000.00', json_decode($log->meta, true)['rate_per_bhori']);
    }

    public function test_several_purities_can_be_entered_at_once_and_blank_ones_are_skipped(): void
    {
        [, $owner, $p22, $p21] = $this->business();

        $this->enter($owner, [$p22 => '118000', $p21 => ''])->assertSessionHasNoErrors();

        $this->assertNotNull($this->current($p22));
        $this->assertNull($this->current($p21));
        $this->assertSame(1, GoldRate::count());
    }

    public function test_a_future_dated_rate_is_not_in_force_until_its_time(): void
    {
        [, $owner, $p22] = $this->business();
        $this->enter($owner, [$p22 => '118000'], ['effective_at' => now()->subHour()->toDateTimeString()]);
        $this->enter($owner, [$p22 => '120000'], ['effective_at' => now()->addDay()->toDateTimeString()])->assertSessionHasNoErrors();

        $this->assertSame('118000.00', $this->current($p22)->rate_per_bhori);
        $this->assertSame('120000.00', RateBook::current(Purity::findOrFail($p22), null, now()->addDays(2))->rate_per_bhori);
    }

    public function test_a_staff_rate_waits_for_approval_and_is_not_in_force_until_approved(): void
    {
        [$shop, $owner, $p22] = $this->business();
        $staff = $this->createStaff($shop, ['rates.view', 'rates.update']);

        $this->enter($staff, [$p22 => '118500'])->assertSessionHasNoErrors();

        $rate = GoldRate::firstOrFail();
        $this->assertSame('pending', $rate->status);
        $this->assertNull($this->current($p22), 'a pending rate must NOT price any invoice');

        $this->actingAs($owner, 'web')->post("/app/rates/{$rate->id}/approve")->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('approved', $rate->fresh()->status);
        $this->assertSame($owner->id, $rate->fresh()->decided_by);
        $this->assertSame('118500.00', $this->current($p22)->rate_per_bhori);
        $this->assertSame(['rate.approve', 'rate.submit'], DB::table('audit_logs')->orderBy('action')->pluck('action')->all());
    }

    public function test_the_author_of_a_rate_can_never_approve_it_even_holding_the_approve_permission(): void
    {
        [$shop, , $p22] = $this->business();
        $both = $this->createStaff($shop, ['rates.view', 'rates.update', 'rates.approve']);

        $this->enter($both, [$p22 => '118500']);
        $rate = GoldRate::firstOrFail();

        $this->actingAs($both, 'web')->post("/app/rates/{$rate->id}/approve")->assertSessionHasErrors('rate');
        $this->actingAs($both, 'web')->post("/app/rates/{$rate->id}/reject")->assertSessionHasErrors('rate');

        $this->assertSame('pending', $rate->fresh()->status);
        $this->assertNull($this->current($p22));
    }

    public function test_staff_without_the_approve_permission_cannot_decide_rates(): void
    {
        [$shop, $owner, $p22] = $this->business();
        $maker = $this->createStaff($shop, ['rates.view', 'rates.update']);
        $other = $this->createStaff($shop, ['rates.view', 'rates.update']);
        $this->enter($maker, [$p22 => '118500']);
        $rate = GoldRate::firstOrFail();

        $this->actingAs($other, 'web')->post("/app/rates/{$rate->id}/approve")->assertForbidden();
        $this->assertSame('pending', $rate->fresh()->status);
    }

    public function test_a_rejected_rate_never_takes_effect_and_keeps_its_reason(): void
    {
        [$shop, $owner, $p22] = $this->business();
        $staff = $this->createStaff($shop, ['rates.view', 'rates.update']);
        $this->enter($staff, [$p22 => '8000']);   // an obvious slip
        $rate = GoldRate::firstOrFail();

        $this->actingAs($owner, 'web')->post("/app/rates/{$rate->id}/reject", ['reason' => 'ভুল রেট'])->assertRedirect();

        $this->assertSame('rejected', $rate->fresh()->status);
        $this->assertSame('ভুল রেট', $rate->fresh()->reject_reason);
        $this->assertNull($this->current($p22));
    }

    public function test_a_decided_rate_cannot_be_decided_again(): void
    {
        [$shop, $owner, $p22] = $this->business();
        $staff = $this->createStaff($shop, ['rates.view', 'rates.update']);
        $this->enter($staff, [$p22 => '118500']);
        $rate = GoldRate::firstOrFail();

        $this->actingAs($owner, 'web')->post("/app/rates/{$rate->id}/approve");
        $this->actingAs($owner, 'web')->post("/app/rates/{$rate->id}/reject")->assertSessionHasErrors('rate');

        $this->assertSame('approved', $rate->fresh()->status);
    }

    public function test_with_approval_switched_off_staff_rates_take_effect_on_entry(): void
    {
        [$shop, , $p22] = $this->business(['settings' => ['rates' => ['require_approval' => false]]]);
        $staff = $this->createStaff($shop, ['rates.view', 'rates.update']);

        $this->enter($staff, [$p22 => '118500']);

        $this->assertSame('approved', GoldRate::firstOrFail()->status);
        $this->assertSame('118500.00', $this->current($p22)->rate_per_bhori);
    }

    // ------------------------------------------------------------------ forward-only history

    public function test_a_rate_dated_before_one_already_in_force_is_refused(): void
    {
        [, $owner, $p22] = $this->business();
        $this->enter($owner, [$p22 => '118000'], ['effective_at' => now()->subHour()->toDateTimeString()]);

        $this->enter($owner, [$p22 => '117000'], ['effective_at' => now()->subDay()->toDateTimeString()])->assertSessionHasErrors("rates.{$p22}");

        $this->assertSame(1, GoldRate::count());
        $this->assertSame('118000.00', $this->current($p22)->rate_per_bhori);
    }

    public function test_a_later_rate_supersedes_the_earlier_and_history_keeps_both(): void
    {
        [, $owner, $p22] = $this->business();
        $this->enter($owner, [$p22 => '118000'], ['effective_at' => now()->subHours(3)->toDateTimeString()]);
        $this->enter($owner, [$p22 => '119000'], ['effective_at' => now()->subHour()->toDateTimeString()]);

        $this->assertSame('119000.00', $this->current($p22)->rate_per_bhori);
        $this->assertSame(2, GoldRate::count());

        $change = RateBook::change($this->current($p22));
        $this->assertSame('1000.00', $change['amount']);
        $this->assertSame('0.85', $change['percent'], '1000 / 118000 = 0.847% → 0.85');
        $this->assertSame('up', $change['direction']);
    }

    public function test_a_large_move_is_flagged_in_the_audit_record_when_an_alert_percentage_is_set(): void
    {
        [, $owner, $p22] = $this->business(['settings' => ['rates' => ['alert_change_percent' => '5']]]);
        $this->enter($owner, [$p22 => '100000'], ['effective_at' => now()->subHours(2)->toDateTimeString()]);
        $this->enter($owner, [$p22 => '104000'], ['effective_at' => now()->subHour()->toDateTimeString()]); // +4% — fine
        $this->enter($owner, [$p22 => '120000'], ['effective_at' => now()->toDateTimeString()]);            // +15.38% — alert

        $alerts = DB::table('audit_logs')->where('action', 'rate.submit')->orderBy('id')->get()->map(fn ($l) => json_decode($l->meta, true)['alert'])->all();
        $this->assertSame([false, false, true], $alerts);
    }

    // ------------------------------------------------------------------ validation

    public function test_bad_rates_are_refused(): void
    {
        [, $owner, $p22] = $this->business();

        foreach (['0', '-5', 'abc', '118000.555', '1e5', '100000000', '১২০০০০'] as $bad) {
            $this->enter($owner, [$p22 => $bad])->assertSessionHasErrors("rates.{$p22}");
        }

        $this->assertSame(0, GoldRate::count());
    }

    public function test_an_inactive_or_unknown_purity_cannot_be_priced(): void
    {
        [$shop, $owner] = $this->business();
        $trad = $this->purityId($shop, 'TRAD');

        $this->enter($owner, [$trad => '90000'])->assertSessionHasErrors("rates.{$trad}");
        $this->enter($owner, [999999 => '90000'])->assertSessionHasErrors('rates.999999');
        $this->assertSame(0, GoldRate::count());
    }

    public function test_a_blank_submission_is_refused(): void
    {
        [, $owner, $p22] = $this->business();

        $this->enter($owner, [$p22 => ''])->assertSessionHasErrors('rates');
    }

    // ------------------------------------------------------------------ branch overrides

    public function test_a_branch_override_needs_its_own_permission(): void
    {
        [$shop, , $p22] = $this->business();
        $branch = $this->createBranch($shop);
        $staff = $this->createStaff($shop, ['rates.view', 'rates.update']);

        $this->enter($staff, [$p22 => '118500'], ['branch_id' => $branch->id])->assertForbidden();
        $this->assertSame(0, GoldRate::count());
    }

    public function test_a_branch_override_applies_only_to_that_branch_and_only_while_it_is_the_newest(): void
    {
        [$shop, $owner, $p22] = $this->business();
        $branchA = $this->createBranch($shop);
        $branchB = $this->createBranch($shop);

        $this->enter($owner, [$p22 => '118000'], ['effective_at' => now()->subHours(3)->toDateTimeString()]);
        $this->enter($owner, [$p22 => '119500'], ['branch_id' => $branchA->id, 'effective_at' => now()->subHours(2)->toDateTimeString()])->assertSessionHasNoErrors();

        $this->assertSame('119500.00', $this->current($p22, $branchA->id)->rate_per_bhori, 'branch A uses its override');
        $this->assertSame('118000.00', $this->current($p22, $branchB->id)->rate_per_bhori, 'branch B is unaffected');
        $this->assertSame('118000.00', $this->current($p22)->rate_per_bhori, 'the business-wide rate is unaffected');

        // a NEWER business-wide rate takes over again for branch A
        $this->enter($owner, [$p22 => '121000'], ['effective_at' => now()->subHour()->toDateTimeString()]);
        $this->assertSame('121000.00', $this->current($p22, $branchA->id)->rate_per_bhori);
    }

    public function test_a_branch_rate_for_another_businesss_shop_is_refused(): void
    {
        [, $owner, $p22] = $this->business();
        [$otherShop] = $this->createShopWithOwner();

        $this->enter($owner, [$p22 => '118000'], ['branch_id' => $otherShop->id])->assertSessionHasErrors('branch_id');
        $this->assertSame(0, GoldRate::withoutGlobalScopes()->count());
    }

    // ------------------------------------------------------------------ immutability (database level)

    public function test_a_rate_cannot_be_edited_or_deleted_even_with_raw_sql(): void
    {
        [, $owner, $p22] = $this->business();
        $this->enter($owner, [$p22 => '118000']);
        $rate = GoldRate::firstOrFail();

        foreach (['rate_per_bhori' => '1.00', 'purity_id' => $p22 + 1, 'effective_at' => now()->subYear(), 'note' => 'edited'] as $col => $val) {
            try {
                DB::table('gold_rates')->where('id', $rate->id)->update([$col => $val]);
                $this->fail("editing {$col} must be refused by the database");
            } catch (QueryException $e) {
                $this->assertMatchesRegularExpression('/cannot be edited/i', $e->getMessage());
            }
        }

        try {
            DB::table('gold_rates')->where('id', $rate->id)->delete();
            $this->fail('deleting a rate must be refused');
        } catch (QueryException $e) {
            $this->assertMatchesRegularExpression('/cannot be deleted/i', $e->getMessage());
        }

        $this->assertSame('118000.00', $rate->fresh()->rate_per_bhori);
    }

    public function test_a_decided_rate_cannot_flip_its_decision_even_with_raw_sql(): void
    {
        [$shop, $owner, $p22] = $this->business();
        $staff = $this->createStaff($shop, ['rates.view', 'rates.update']);
        $this->enter($staff, [$p22 => '118500']);
        $rate = GoldRate::firstOrFail();
        $this->actingAs($owner, 'web')->post("/app/rates/{$rate->id}/approve");

        $this->expectException(QueryException::class);
        DB::table('gold_rates')->where('id', $rate->id)->update(['status' => 'rejected']);
    }

    // ------------------------------------------------------------------ the rates page

    public function test_the_rates_page_shows_current_rates_with_per_gram_and_change(): void
    {
        [, $owner, $p22] = $this->business();
        $this->enter($owner, [$p22 => '118000'], ['effective_at' => now()->subHours(2)->toDateTimeString()]);
        $this->enter($owner, [$p22 => '119000'], ['effective_at' => now()->subHour()->toDateTimeString()]);

        $this->actingAs($owner, 'web')->get('/app/rates')->assertOk()->assertInertia(fn ($page) => $page
            ->component('App/Rates/Index')
            ->has('purities', 6)
            ->where('purities.1.code', '22K')
            ->where('purities.1.current.rate_per_bhori', '119000.00')
            // 119000 / 11.664: 11.664 × 10202 = 118,996.128; remainder 3.872 / 11.664 = 0.332 → 10202.33
            ->where('purities.1.current.per_gram', '10202.33')
            ->where('purities.1.current.change.percent', '0.85')
            ->where('purities.1.current.change.direction', 'up')
            ->where('autoFetch.enabled', false)
            ->where('can.approve', true)
        );
    }

    public function test_staff_without_rates_view_cannot_open_the_page(): void
    {
        [$shop] = $this->business();
        $staff = $this->createStaff($shop, ['sales.view']);

        $this->actingAs($staff, 'web')->get('/app/rates')->assertForbidden();
    }

    // ------------------------------------------------------------------ purities

    public function test_a_purity_must_have_a_fineness_before_it_can_be_activated(): void
    {
        [$shop, $owner] = $this->business();
        $trad = $this->purityId($shop, 'TRAD');

        $this->actingAs($owner, 'web')->patch("/app/purities/{$trad}", ['is_active' => true])->assertSessionHasErrors('fineness');
        $this->assertFalse(Purity::find($trad)->is_active);

        $this->actingAs($owner, 'web')->patch("/app/purities/{$trad}", ['fineness' => '0.7', 'is_active' => true])->assertSessionHasNoErrors();
        $this->assertTrue(Purity::find($trad)->is_active);
        $this->assertSame('0.7000000000', Purity::find($trad)->fineness);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'purity.update')->where('sensitive', 1)->count());
    }

    public function test_fineness_must_be_between_zero_and_one(): void
    {
        [$shop, $owner] = $this->business();
        $trad = $this->purityId($shop, 'TRAD');

        foreach (['0', '-0.5', '1.2', 'abc', '95'] as $bad) {
            $this->actingAs($owner, 'web')->patch("/app/purities/{$trad}", ['fineness' => $bad])->assertSessionHasErrors('fineness');
        }
    }

    public function test_a_custom_purity_can_be_added_and_then_priced(): void
    {
        [, $owner] = $this->business();

        $this->actingAs($owner, 'web')->post('/app/purities', [
            'code' => 'hm22', 'label_bn' => 'হলমার্ক ২২', 'label_en' => 'Hallmark 22', 'metal' => 'gold', 'fineness' => '0.916',
        ])->assertSessionHasNoErrors();

        $p = Purity::where('code', 'HM22')->firstOrFail();
        $this->assertFalse($p->is_system);
        $this->enter($owner, [$p->id => '117000'])->assertSessionHasNoErrors();
        $this->assertSame('117000.00', RateBook::current($p)->rate_per_bhori);
    }

    public function test_duplicate_purity_codes_are_refused_per_business_but_allowed_across_businesses(): void
    {
        [$shopA, $ownerA] = $this->business();
        [$shopB, $ownerB] = $this->business();

        $this->actingAs($ownerA, 'web')->post('/app/purities', ['code' => '22K', 'label_bn' => 'x', 'label_en' => 'x', 'metal' => 'gold', 'fineness' => '0.9'])->assertSessionHasErrors('code');
        $this->actingAs($ownerB, 'web')->post('/app/purities', ['code' => 'MINE', 'label_bn' => 'x', 'label_en' => 'x', 'metal' => 'gold', 'fineness' => '0.9'])->assertSessionHasNoErrors();
        $this->actingAs($ownerA, 'web')->post('/app/purities', ['code' => 'MINE', 'label_bn' => 'x', 'label_en' => 'x', 'metal' => 'gold', 'fineness' => '0.9'])->assertSessionHasNoErrors();
    }
}
