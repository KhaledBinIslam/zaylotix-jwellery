<?php

namespace Tests\Feature\Settings;

use App\Models\ActivityLog;
use App\Support\Inventory\InventorySettings;
use App\Support\Mortgage\MortgageService;
use App\Support\OldGold\OldGoldService;
use App\Support\Sales\InvoiceService;
use App\Support\Tenancy;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Sales\SalesTestCase;

/**
 * Settings screen sections for the finished modules: inventory, invoicing, old gold, mortgage, karigar.
 * Values are validated server-side, stored as exact strings, audited, refused from a branch, and actually
 * picked up by the module that reads them.
 */
class NewModuleSettingsTest extends SalesTestCase
{
    private function save(array $data, $user = null, ?int $branchId = null)
    {
        $req = $this->actingAs($user ?? $this->owner, 'web')->from('/app/settings');
        if ($branchId) {
            $req = $req->withSession(['active_branch_id' => $branchId]);
        }

        return $req->patch('/app/settings', $data);
    }

    private function stored(string $key): mixed
    {
        return data_get($this->shop->fresh()->settings, $key);
    }

    private function policy(array $over = []): array
    {
        return ['mortgage' => ['default_policy' => $over + [
            'method' => 'simple_on_outstanding', 'monthly_rate_percent' => '2.50', 'fixed_monthly_amount' => '',
            'day_count' => 'thirty_day_month', 'allocation' => 'interest_first',
            'grace_days' => '7', 'minimum_charge_days' => '15', 'rounding_scale' => '2', 'rounding_mode' => 'half_up',
        ]]];
    }

    // ------------------------------------------------------------------ valid values, exact strings

    public function test_valid_values_are_stored_as_exact_strings(): void
    {
        $this->save([
            'inventory' => ['tag_prefix' => 'GA-1.x_', 'require_adjust_approval' => false],
            'invoicing' => ['number_prefix' => 'SL2'],
            'oldgold' => ['deduction_percent' => '2.50'],
            'mortgage' => ['agreement_text' => "Line 1\n<b>not html</b>", 'receipt_text' => 'Thanks', 'due_soon_days' => 10, 'number_prefix' => 'BK'],
            'karigar' => ['default_wastage_percent' => '7.250'],
        ])->assertSessionHasNoErrors()->assertRedirect('/app/settings');

        $this->assertSame('GA-1.x_', $this->stored('inventory.tag_prefix'));
        $this->assertFalse($this->stored('inventory.require_adjust_approval'));
        $this->assertSame('SL2', $this->stored('invoicing.number_prefix'));
        $this->assertSame('2.50', $this->stored('oldgold.deduction_percent'));
        $this->assertSame("Line 1\n<b>not html</b>", $this->stored('mortgage.agreement_text'));
        $this->assertSame('Thanks', $this->stored('mortgage.receipt_text'));
        $this->assertSame('10', $this->stored('mortgage.due_soon_days'));
        $this->assertSame('BK', $this->stored('mortgage.number_prefix'));
        $this->assertSame('7.250', $this->stored('karigar.default_wastage_percent'));
    }

    public function test_mortgage_policy_is_normalised_with_capitalisation_forced_to_none(): void
    {
        $this->save($this->policy(['capitalization' => 'monthly']))->assertSessionHasNoErrors();

        $this->assertSame([
            'method' => 'simple_on_outstanding', 'monthly_rate_percent' => '2.50', 'fixed_monthly_amount' => null,
            'day_count' => 'thirty_day_month', 'allocation' => 'interest_first', 'grace_days' => '7', 'minimum_charge_days' => '15',
            'capitalization' => 'none', 'rounding_scale' => '2', 'rounding_mode' => 'half_up',
        ], $this->stored('mortgage.default_policy'));

        // fixed method keeps only the amount
        $this->save($this->policy(['method' => 'fixed_per_month', 'fixed_monthly_amount' => '500.50']))->assertSessionHasNoErrors();
        $this->assertNull($this->stored('mortgage.default_policy.monthly_rate_percent'));
        $this->assertSame('500.50', $this->stored('mortgage.default_policy.fixed_monthly_amount'));

        // no method = no default policy at all (nothing is invented)
        $this->save($this->policy(['method' => '']))->assertSessionHasNoErrors();
        $this->assertNull($this->stored('mortgage.default_policy'));
    }

    public function test_empty_values_clear_to_null(): void
    {
        $this->save(['oldgold' => ['deduction_percent' => '3'], 'karigar' => ['default_wastage_percent' => '5']]);
        $this->save(['oldgold' => ['deduction_percent' => ''], 'karigar' => ['default_wastage_percent' => ''], 'inventory' => ['tag_prefix' => '']])->assertSessionHasNoErrors();

        $this->assertNull($this->stored('oldgold.deduction_percent'));
        $this->assertNull($this->stored('karigar.default_wastage_percent'));
        $this->assertNull($this->stored('inventory.tag_prefix'));
    }

    // ------------------------------------------------------------------ invalid values

    public static function invalidValues(): array
    {
        return [
            'tag prefix too long' => [['inventory' => ['tag_prefix' => 'ABCDEFGHIJKLM']], 'inventory.tag_prefix'],
            'tag prefix bad char' => [['inventory' => ['tag_prefix' => 'GA 1']], 'inventory.tag_prefix'],
            'tag prefix slash' => [['inventory' => ['tag_prefix' => 'GA/1']], 'inventory.tag_prefix'],
            'adjust approval not bool' => [['inventory' => ['require_adjust_approval' => 'maybe']], 'inventory.require_adjust_approval'],
            'invoice prefix lowercase' => [['invoicing' => ['number_prefix' => 'inv']], 'invoicing.number_prefix'],
            'invoice prefix hyphen' => [['invoicing' => ['number_prefix' => 'IN-V']], 'invoicing.number_prefix'],
            'invoice prefix too long' => [['invoicing' => ['number_prefix' => 'ABCDEFGHIJKLM']], 'invoicing.number_prefix'],
            'deduction 100' => [['oldgold' => ['deduction_percent' => '100']], 'oldgold.deduction_percent'],
            'deduction 3 dp' => [['oldgold' => ['deduction_percent' => '2.555']], 'oldgold.deduction_percent'],
            'deduction negative' => [['oldgold' => ['deduction_percent' => '-1']], 'oldgold.deduction_percent'],
            'deduction text' => [['oldgold' => ['deduction_percent' => 'abc']], 'oldgold.deduction_percent'],
            'deduction exponent' => [['oldgold' => ['deduction_percent' => '1e1']], 'oldgold.deduction_percent'],
            'method unknown' => [['mortgage' => ['default_policy' => ['method' => 'compound', 'day_count' => 'actual_365', 'allocation' => 'interest_first']]], 'mortgage.default_policy.method'],
            'rate missing' => [['mortgage' => ['default_policy' => ['method' => 'flat_on_original', 'day_count' => 'actual_365', 'allocation' => 'interest_first']]], 'mortgage.default_policy.monthly_rate_percent'],
            'rate bad' => [['mortgage' => ['default_policy' => ['method' => 'flat_on_original', 'monthly_rate_percent' => '2.123456', 'day_count' => 'actual_365', 'allocation' => 'interest_first']]], 'mortgage.default_policy.monthly_rate_percent'],
            'fixed missing' => [['mortgage' => ['default_policy' => ['method' => 'fixed_per_month', 'day_count' => 'actual_365', 'allocation' => 'interest_first']]], 'mortgage.default_policy.fixed_monthly_amount'],
            'day count missing' => [['mortgage' => ['default_policy' => ['method' => 'fixed_per_month', 'fixed_monthly_amount' => '100', 'allocation' => 'interest_first']]], 'mortgage.default_policy.day_count'],
            'day count unknown' => [['mortgage' => ['default_policy' => ['method' => 'fixed_per_month', 'fixed_monthly_amount' => '100', 'day_count' => 'actual_360', 'allocation' => 'interest_first']]], 'mortgage.default_policy.day_count'],
            'allocation unknown' => [['mortgage' => ['default_policy' => ['method' => 'fixed_per_month', 'fixed_monthly_amount' => '100', 'day_count' => 'actual_365', 'allocation' => 'random']]], 'mortgage.default_policy.allocation'],
            'grace negative' => [['mortgage' => ['default_policy' => ['grace_days' => '-1']]], 'mortgage.default_policy.grace_days'],
            'min charge text' => [['mortgage' => ['default_policy' => ['minimum_charge_days' => 'ten']]], 'mortgage.default_policy.minimum_charge_days'],
            'rounding scale 9' => [['mortgage' => ['default_policy' => ['rounding_scale' => '9']]], 'mortgage.default_policy.rounding_scale'],
            'rounding mode unknown' => [['mortgage' => ['default_policy' => ['rounding_mode' => 'bankers']]], 'mortgage.default_policy.rounding_mode'],
            'agreement too long' => [['mortgage' => ['agreement_text' => str_repeat('a', 5001)]], 'mortgage.agreement_text'],
            'receipt too long' => [['mortgage' => ['receipt_text' => str_repeat('a', 5001)]], 'mortgage.receipt_text'],
            'due soon 0' => [['mortgage' => ['due_soon_days' => '0']], 'mortgage.due_soon_days'],
            'due soon 61' => [['mortgage' => ['due_soon_days' => '61']], 'mortgage.due_soon_days'],
            'mortgage prefix bad' => [['mortgage' => ['number_prefix' => 'bn-1']], 'mortgage.number_prefix'],
            'wastage over 100' => [['karigar' => ['default_wastage_percent' => '100.01']], 'karigar.default_wastage_percent'],
            'wastage negative' => [['karigar' => ['default_wastage_percent' => '-2']], 'karigar.default_wastage_percent'],
            'wastage text' => [['karigar' => ['default_wastage_percent' => 'x']], 'karigar.default_wastage_percent'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidValues')]
    public function test_invalid_values_are_refused_and_nothing_is_stored(array $data, string $errorKey): void
    {
        $before = $this->shop->fresh()->settings;
        $this->save($data)->assertSessionHasErrors($errorKey);
        $this->assertSame($before, $this->shop->fresh()->settings);
    }

    public function test_boundaries_are_accepted(): void
    {
        $this->save([
            'oldgold' => ['deduction_percent' => '99.99'],
            'karigar' => ['default_wastage_percent' => '100'],
            'mortgage' => ['due_soon_days' => '60', 'agreement_text' => str_repeat('a', 5000)],
            'inventory' => ['tag_prefix' => 'ABCDEFGHIJKL'],
        ])->assertSessionHasNoErrors();
        $this->assertSame('99.99', $this->stored('oldgold.deduction_percent'));
        $this->assertSame('100', $this->stored('karigar.default_wastage_percent'));
        $this->assertSame('60', $this->stored('mortgage.due_soon_days'));
        $this->save(['oldgold' => ['deduction_percent' => '0'], 'karigar' => ['default_wastage_percent' => '0']])->assertSessionHasNoErrors();
        $this->assertSame('0', $this->stored('oldgold.deduction_percent'));
    }

    public function test_bangla_attribute_names_are_used_in_messages(): void
    {
        $this->save(['oldgold' => ['deduction_percent' => 'abc']])
            ->assertSessionHasErrors(['oldgold.deduction_percent' => __('validation.regex', ['attribute' => 'পুরাতন স্বর্ণে খাদ বাদ (%)'])]);
    }

    // ------------------------------------------------------------------ permission & branch

    public function test_staff_without_settings_manage_cannot_save_or_view(): void
    {
        $staff = $this->createStaff($this->shop, ['inventory.view']);
        $this->actingAs($staff, 'web')->get('/app/settings')->assertForbidden();
        $this->actingAs($staff, 'web')->patch('/app/settings', ['oldgold' => ['deduction_percent' => '5']])->assertForbidden();
        $this->assertNull($this->stored('oldgold.deduction_percent'));
    }

    public function test_staff_with_settings_manage_can_save(): void
    {
        $staff = $this->createStaff($this->shop, ['settings.manage']);
        $this->save(['oldgold' => ['deduction_percent' => '1.5']], $staff)->assertSessionHasNoErrors();
        $this->assertSame('1.5', $this->stored('oldgold.deduction_percent'));
    }

    public function test_a_branch_cannot_edit_business_settings_but_reads_the_main_shops(): void
    {
        $branch = $this->createBranch($this->shop);
        $this->save(['oldgold' => ['deduction_percent' => '4'], 'inventory' => ['tag_prefix' => 'MN']])->assertSessionHasNoErrors()->assertRedirect();

        $this->save(['oldgold' => ['deduction_percent' => '9'], 'invoicing' => ['number_prefix' => 'BR']], branchId: $branch->id)->assertStatus(422);
        $this->assertSame('4', $this->stored('oldgold.deduction_percent'));
        $this->assertNull($this->stored('invoicing.number_prefix'));
        $this->assertNull(data_get($branch->fresh()->settings, 'oldgold.deduction_percent'));

        Tenancy::forgetShopCache(); // the test process keeps the per-request shop cache between requests
        $this->actingAs($this->owner, 'web')->withSession(['active_branch_id' => $branch->id])->get('/app/settings')
            ->assertInertia(fn (Assert $p) => $p->component('App/Settings/Index')
                ->where('isBranch', true)
                ->where('settings.oldgold.deduction_percent', '4')
                ->where('settings.inventory.tag_prefix', 'MN'));
    }

    // ------------------------------------------------------------------ audit

    public function test_changes_are_audited_and_money_legal_changes_are_sensitive(): void
    {
        $this->save(['oldgold' => ['deduction_percent' => '2.25']]);
        $row = ActivityLog::withoutGlobalScopes()->where('action', 'settings.update')->latest('id')->first();
        $this->assertNotNull($row);
        $this->assertTrue($row->sensitive);
        $this->assertSame(['from' => null, 'to' => '2.25'], $row->meta['changes']['oldgold.deduction_percent']);

        $this->save($this->policy());
        $row = ActivityLog::withoutGlobalScopes()->where('action', 'settings.update')->latest('id')->first();
        $this->assertTrue($row->sensitive);
        $this->assertSame('2.50', $row->meta['changes']['mortgage.default_policy']['to']['monthly_rate_percent']);

        // a non-money change (tag prefix) is audited but not sensitive
        $this->save(['inventory' => ['tag_prefix' => 'T']]);
        $row = ActivityLog::withoutGlobalScopes()->where('action', 'settings.update')->latest('id')->first();
        $this->assertFalse($row->sensitive);
        $this->assertSame(['from' => null, 'to' => 'T'], $row->meta['changes']['inventory.tag_prefix']);
        $this->assertSame(3, ActivityLog::withoutGlobalScopes()->where('action', 'settings.update')->count());
    }

    // ------------------------------------------------------------------ page props

    public function test_page_shows_null_for_unset_values_and_the_saved_ones(): void
    {
        $this->actingAs($this->owner, 'web')->get('/app/settings')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('App/Settings/Index')
                ->where('settings.inventory.tag_prefix', null)
                ->where('settings.inventory.require_adjust_approval', true)
                ->where('settings.invoicing.number_prefix', null)
                ->where('settings.invoicing.default_prefix', 'INV')
                ->where('settings.oldgold.deduction_percent', null)
                ->where('settings.mortgage.default_policy.method', null)
                ->where('settings.mortgage.effective_due_soon_days', 7)
                ->where('settings.karigar.default_wastage_percent', null));

        $this->save($this->policy() + ['karigar' => ['default_wastage_percent' => '12.5']]);
        $this->actingAs($this->owner, 'web')->get('/app/settings')
            ->assertInertia(fn (Assert $p) => $p
                ->where('settings.mortgage.default_policy.monthly_rate_percent', '2.50')
                ->where('settings.mortgage.default_policy.grace_days', '7')
                ->where('settings.karigar.default_wastage_percent', '12.5'));
    }

    // ------------------------------------------------------------------ modules pick the value up

    public function test_tag_prefix_appears_on_the_next_received_item_and_adjust_approval_flag_is_read(): void
    {
        $this->save(['inventory' => ['tag_prefix' => 'GA-', 'require_adjust_approval' => false]])->assertSessionHasNoErrors();
        Tenancy::forgetShopCache();

        $item = $this->piece22();
        $this->assertStringStartsWith('GA-', $item->tag_no);
        $this->assertFalse(InventorySettings::requireAdjustApproval($this->shop->fresh()));
    }

    public function test_invoice_prefix_is_used_on_the_next_invoice(): void
    {
        $this->save(['invoicing' => ['number_prefix' => 'SALE']])->assertSessionHasNoErrors();
        Tenancy::forgetShopCache();

        $a = $this->piece22();
        $inv = $this->issue(['items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500')]);
        $this->assertSame('SALE-'.$this->shop->id.'-000001', $inv->number);
    }

    public function test_deduction_percent_changes_an_old_gold_quote(): void
    {
        $line = ['lines' => [['purity_id' => $this->purityId($this->shop, '22K'), 'gross_weight' => '11.664']]];

        $this->actAs($this->owner);
        $before = OldGoldService::quote($line);
        $this->assertSame('0.00', $before['totals']['deduction_total']);

        $this->save(['oldgold' => ['deduction_percent' => '2.50']])->assertSessionHasNoErrors();
        Tenancy::forgetShopCache();
        $this->actAs($this->owner);
        $after = OldGoldService::quote($line);
        // 118,000.00 × 2.50 % = 2,950.00 exactly
        $this->assertSame('2.5', $after['shop_deduction_percent']);
        $this->assertSame('2950.00', $after['totals']['deduction_total']);
        $this->assertSame('115050.00', $after['totals']['total_value']);
    }

    public function test_mortgage_reads_the_saved_policy_due_soon_days(): void
    {
        $this->save($this->policy())->assertSessionHasNoErrors();
        $this->save(['mortgage' => ['due_soon_days' => '21', 'number_prefix' => 'BK']])->assertSessionHasNoErrors();
        Tenancy::forgetShopCache();

        $shop = $this->shop->fresh();
        $this->assertSame(21, MortgageService::dueSoonDays($shop));
        $this->assertSame([
            'interest_method' => 'simple_on_outstanding', 'monthly_rate_percent' => '2.50', 'fixed_monthly_amount' => null,
            'day_count' => 'thirty_day_month', 'allocation' => 'interest_first', 'minimum_charge_days' => '15', 'grace_days' => '7',
            'rounding_scale' => '2', 'rounding_mode' => 'half_up',
        ], MortgageService::defaults($shop));
        // and the stored policy is a valid library policy
        $p = \App\Support\Mortgage\InterestPolicy::fromArray($shop->setting('mortgage.default_policy'));
        $this->assertSame('none', $p->capitalization->value);
        $this->assertSame('BK', $shop->setting('mortgage.number_prefix'));
    }

    public function test_existing_sections_still_save_alongside_the_new_ones(): void
    {
        $this->save(['pricing' => ['vat_rate' => '7.50'], 'invoice' => ['prefix' => 'OLD'], 'invoicing' => ['number_prefix' => 'NEW']])->assertSessionHasNoErrors();
        $this->assertSame('7.50', $this->stored('pricing.vat_rate'));
        $this->assertSame('OLD', $this->stored('invoice.prefix'));
        $this->assertSame('NEW', $this->stored('invoicing.number_prefix'));
        $this->assertSame('NEW', InvoiceService::prefix($this->shop->fresh()));
    }
}
