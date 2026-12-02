<?php

namespace Tests\Feature\Rates;

use App\Support\Gold\RateBook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * Module 3 — the calculator endpoint. Every figure is computed on the server with exact decimals; expected values
 * below are worked out by hand (the working is in each comment) and never copied from the code's output.
 */
class CalculatorTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    private function business(array $shopAttrs = [], ?string $rate22 = '118000'): array
    {
        [$shop, $owner] = $this->createShopWithOwner($shopAttrs);
        $this->seedPurities($shop);
        $p22 = $this->purityId($shop, '22K');
        if ($rate22 !== null) {
            $this->actingAs($owner, 'web')->post('/app/rates', ['rates' => [$p22 => $rate22], 'source' => 'manual', 'effective_at' => now()->subMinute()->toDateTimeString()])->assertSessionHasNoErrors();
        }

        return [$shop, $owner, $p22];
    }

    private function quote(object $as, array $body)
    {
        return $this->actingAs($as, 'web')->postJson('/app/calculator/quote', $body);
    }

    // ------------------------------------------------------------------ exact results

    public function test_one_bhori_22k_with_ten_percent_making(): void
    {
        [, $owner, $p22] = $this->business();

        // 11.664 g × 118000 / 11.664 = 118000.00 ; making 10% = 11800.00 ; no tax ; total 129800.00
        // fine weight = 11.664 × 0.9166666667 = 10.69200 (to 5 dp)
        $this->quote($owner, ['purity_id' => $p22, 'gross' => ['mode' => 'traditional', 'bhori' => '1'], 'making' => ['type' => 'percent_of_gold', 'value' => '10']])
            ->assertOk()
            ->assertJsonPath('breakdown.gold_value', '118000')
            ->assertJsonPath('breakdown.making_charge', '11800')
            ->assertJsonPath('breakdown.tax', '0')
            ->assertJsonPath('breakdown.grand_total', '129800')
            ->assertJsonPath('breakdown.fine_weight', '10.692')
            ->assertJsonPath('weights.gross.grams', '11.664')
            ->assertJsonPath('weights.gross.text_en', '1 bhori')
            ->assertJsonPath('rate.manual', false)
            ->assertJsonPath('rate.per_bhori', '118000');
    }

    public function test_a_traditional_weight_with_wastage_making_per_gram_and_stone_charge(): void
    {
        [, $owner, $p22] = $this->business();

        // 2 bhori 3 ana 4 ratti = 23.328 + 2.187 + 0.486 = 26.001 g
        // gold  = 26.001 × 118000 / 11.664                  = 263,041.67
        // waste = 6.25% × 26.001 = 1.6250625 g → ×118000/11.664 = 16,440.10
        // make  = 26.001 g × 500 = 13,000.50   stone = 2,000
        // total = 263,041.67 + 16,440.10 + 13,000.50 + 2,000 = 294,482.27
        $this->quote($owner, [
            'purity_id' => $p22,
            'gross' => ['mode' => 'traditional', 'bhori' => '2', 'ana' => '3', 'ratti' => '4', 'point' => '0'],
            'wastage' => ['type' => 'percent', 'value' => '6.25'],
            'making' => ['type' => 'per_gram', 'value' => '500'],
            'stone_charge' => '2000',
        ])->assertOk()
            ->assertJsonPath('weights.gross.grams', '26.001')
            ->assertJsonPath('breakdown.gold_value', '263041.67')
            ->assertJsonPath('breakdown.wastage_value', '16440.1')
            ->assertJsonPath('breakdown.making_charge', '13000.5')
            ->assertJsonPath('breakdown.stone_charge', '2000')
            ->assertJsonPath('breakdown.grand_total', '294482.27')
            ->assertJsonPath('weights.gross.text_en', '2 bhori 3 ana 4 ratti')
            ->assertJsonPath('weights.gross.text_bn', '2 ভরি 3 আনা 4 রতি');
    }

    public function test_stone_weight_is_deducted_from_the_gold_weight(): void
    {
        [, $owner, $p22] = $this->business();

        // gross 12.000 g, stone 0.336 g → net 11.664 g = exactly 1 bhori → gold 118000.00
        $this->quote($owner, ['purity_id' => $p22, 'gross' => ['mode' => 'gram', 'gram' => '12'], 'stone' => ['mode' => 'gram', 'gram' => '0.336']])
            ->assertOk()
            ->assertJsonPath('weights.net.grams', '11.664')
            ->assertJsonPath('breakdown.gold_value', '118000');
    }

    public function test_vat_comes_from_the_shops_own_settings_and_applies_to_the_chosen_base(): void
    {
        // 1 bhori at 118000 + fixed making 10,000 → subtotal 128,000 ; VAT 10% on MAKING ONLY = 1,000 ; total 129,000
        [, $owner, $p22] = $this->business(['settings' => ['pricing' => ['vat_rate' => '10', 'vat_base' => 'making_only']]]);

        $this->quote($owner, ['purity_id' => $p22, 'gross' => ['mode' => 'traditional', 'bhori' => '1'], 'making' => ['type' => 'fixed', 'value' => '10000']])
            ->assertOk()
            ->assertJsonPath('breakdown.subtotal', '128000')
            ->assertJsonPath('breakdown.taxable_base', '10000')
            ->assertJsonPath('breakdown.tax', '1000')
            ->assertJsonPath('breakdown.grand_total', '129000')
            ->assertJsonPath('tax.configured', true);
    }

    public function test_no_vat_is_ever_assumed_when_the_shop_has_not_configured_one(): void
    {
        [, $owner, $p22] = $this->business();

        $this->quote($owner, ['purity_id' => $p22, 'gross' => ['mode' => 'traditional', 'bhori' => '1']])
            ->assertOk()
            ->assertJsonPath('breakdown.tax', '0')
            ->assertJsonPath('tax.configured', false);
    }

    public function test_a_vat_rate_without_a_chosen_base_is_refused_rather_than_guessed(): void
    {
        [, $owner, $p22] = $this->business(['settings' => ['pricing' => ['vat_rate' => '7.5']]]);

        $this->quote($owner, ['purity_id' => $p22, 'gross' => ['mode' => 'traditional', 'bhori' => '1']])
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'ভ্যাট'));
    }

    public function test_the_shops_rounding_step_applies_and_the_difference_is_a_separate_line(): void
    {
        // rate 118003 → gold 118003.00 ; making 10% = 11800.30 ; total 129803.30 ; step 10 (half-up) → 129800 ; round-off −3.30
        [, $owner, $p22] = $this->business(['settings' => ['pricing' => ['round_step' => '10']]], rate22: '118003');

        $this->quote($owner, ['purity_id' => $p22, 'gross' => ['mode' => 'traditional', 'bhori' => '1'], 'making' => ['type' => 'percent_of_gold', 'value' => '10']])
            ->assertOk()
            ->assertJsonPath('breakdown.total_before_rounding', '129803.3')
            ->assertJsonPath('breakdown.round_off', '-3.3')
            ->assertJsonPath('breakdown.grand_total', '129800');
    }

    public function test_discounts(): void
    {
        [, $owner, $p22] = $this->business();
        $body = ['purity_id' => $p22, 'gross' => ['mode' => 'traditional', 'bhori' => '1']];

        // 5% of 118000 = 5900 → 112100
        $this->quote($owner, $body + ['discount' => ['type' => 'percent', 'value' => '5']])->assertOk()->assertJsonPath('breakdown.discount', '5900')->assertJsonPath('breakdown.grand_total', '112100');
        // fixed 3000 → 115000
        $this->quote($owner, $body + ['discount' => ['type' => 'fixed', 'value' => '3000']])->assertOk()->assertJsonPath('breakdown.grand_total', '115000');
        // a discount larger than the price is refused
        $this->quote($owner, $body + ['discount' => ['type' => 'fixed', 'value' => '999999']])->assertStatus(422);
        $this->quote($owner, $body + ['discount' => ['type' => 'percent', 'value' => '101']])->assertStatus(422);
    }

    // ------------------------------------------------------------------ rates used

    public function test_the_current_approved_rate_is_used_and_a_pending_one_is_ignored(): void
    {
        [$shop, $owner, $p22] = $this->business();
        $staff = $this->createStaff($shop, ['rates.view', 'rates.update']);
        $this->actingAs($staff, 'web')->post('/app/rates', ['rates' => [$p22 => '150000'], 'source' => 'manual']);   // pending

        $this->quote($owner, ['purity_id' => $p22, 'gross' => ['mode' => 'traditional', 'bhori' => '1']])
            ->assertOk()->assertJsonPath('breakdown.gold_value', '118000')->assertJsonPath('rate.manual', false);
    }

    public function test_a_hand_typed_rate_is_used_and_labelled_manual(): void
    {
        [, $owner, $p22] = $this->business(rate22: null);

        $this->quote($owner, ['purity_id' => $p22, 'rate_per_bhori' => '100000', 'gross' => ['mode' => 'traditional', 'bhori' => '1']])
            ->assertOk()->assertJsonPath('breakdown.gold_value', '100000')->assertJsonPath('rate.manual', true);
    }

    public function test_with_no_approved_rate_and_no_manual_rate_the_user_is_told_why(): void
    {
        [, $owner, $p22] = $this->business(rate22: null);

        $this->quote($owner, ['purity_id' => $p22, 'gross' => ['mode' => 'traditional', 'bhori' => '1']])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'রেট'));
    }

    public function test_a_branch_override_rate_is_used_by_that_branch(): void
    {
        [$shop, $owner, $p22] = $this->business();
        $branch = $this->createBranch($shop);
        $this->actingAs($owner, 'web')->post('/app/rates', ['rates' => [$p22 => '121000'], 'source' => 'manual', 'branch_id' => $branch->id, 'effective_at' => now()->toDateTimeString()])->assertSessionHasNoErrors();

        // the owner working inside that branch (the branch switcher stores the active branch in the session)
        $this->actingAs($owner, 'web')->withSession(['active_branch_id' => $branch->id])
            ->postJson('/app/calculator/quote', ['purity_id' => $p22, 'gross' => ['mode' => 'traditional', 'bhori' => '1']])
            ->assertOk()->assertJsonPath('breakdown.gold_value', '121000');

        // …while the same owner at the main shop still gets the business-wide rate (a session persists across the
        // requests of one test, so the branch choice is dropped explicitly)
        $this->flushSession();
        $this->actingAs($owner, 'web')
            ->postJson('/app/calculator/quote', ['purity_id' => $p22, 'gross' => ['mode' => 'traditional', 'bhori' => '1']])
            ->assertOk()->assertJsonPath('breakdown.gold_value', '118000');
    }

    // ------------------------------------------------------------------ refusals

    public function test_a_purity_without_a_fineness_cannot_be_priced(): void
    {
        [$shop, $owner] = $this->business();
        $trad = $this->purityId($shop, 'TRAD');

        $this->quote($owner, ['purity_id' => $trad, 'rate_per_bhori' => '90000', 'gross' => ['mode' => 'gram', 'gram' => '10']])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'fineness'));
    }

    public function test_bad_numbers_are_refused_with_a_readable_message_and_never_a_server_error(): void
    {
        [, $owner, $p22] = $this->business();

        foreach ([
            ['gross' => ['mode' => 'gram', 'gram' => 'abc']],
            ['gross' => ['mode' => 'gram', 'gram' => '-5']],
            ['gross' => ['mode' => 'gram', 'gram' => '10'], 'stone' => ['mode' => 'gram', 'gram' => '11']],   // stone > gross
            ['gross' => ['mode' => 'gram', 'gram' => '10'], 'making' => ['type' => 'fixed', 'value' => 'x']],
            ['gross' => ['mode' => 'gram', 'gram' => '10'], 'rate_per_bhori' => '0'],
            ['gross' => ['mode' => 'gram', 'gram' => '10'], 'rate_per_bhori' => '-1'],
        ] as $body) {
            $res = $this->quote($owner, ['purity_id' => $p22] + $body);
            $this->assertSame(422, $res->status(), json_encode($body));
            $this->assertNotEmpty($res->json('message'), json_encode($body));
        }
    }

    public function test_the_server_never_returns_floats(): void
    {
        [, $owner, $p22] = $this->business();

        $res = $this->quote($owner, ['purity_id' => $p22, 'gross' => ['mode' => 'gram', 'gram' => '10.123456'], 'making' => ['type' => 'percent_of_gold', 'value' => '7.5']])->assertOk();

        $payload = $res->json();
        array_walk_recursive($payload, function ($v, $k) {
            $this->assertFalse(is_float($v), "float leaked at '{$k}': {$v}");
        });
    }

    // ------------------------------------------------------------------ access

    public function test_staff_need_the_calculator_permission(): void
    {
        [$shop, , $p22] = $this->business();
        $without = $this->createStaff($shop, ['rates.view']);
        $with = $this->createStaff($shop, ['calculator.use']);
        $body = ['purity_id' => $p22, 'gross' => ['mode' => 'traditional', 'bhori' => '1']];

        $this->actingAs($without, 'web')->get('/app/calculator')->assertForbidden();
        $this->quote($without, $body)->assertForbidden();
        $this->actingAs($with, 'web')->get('/app/calculator')->assertOk();
        $this->quote($with, $body)->assertOk();
    }

    public function test_the_page_lists_only_priceable_purities_with_their_current_rate(): void
    {
        [, $owner] = $this->business();

        $this->actingAs($owner, 'web')->get('/app/calculator')->assertOk()->assertInertia(fn ($page) => $page
            ->component('App/Calculator/Index')
            ->has('purities', 4)                     // 24K 22K 21K 18K — traditional & silver are inactive/unconfigured
            ->where('purities.1.code', '22K')
            ->where('purities.1.rate.per_bhori', '118000.00')
            ->where('purities.0.rate', null)         // 24K has no rate yet
            ->where('tax.configured', false)
        );
    }

    public function test_an_unauthenticated_request_is_turned_away(): void
    {
        $this->postJson('/app/calculator/quote', [])->assertUnauthorized();
    }
}
