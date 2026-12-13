<?php

namespace Tests\Feature\Rates;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/** Karat converter: hand-checked goldsmith sums (1 ana = 0.729 g, 1 ratti = 0.1215 g, 1 point = 0.01215 g). */
class KaratConverterTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    private function calc(array $weight, string $from, string $to, ?string $add = null)
    {
        [, $owner] = $this->createShopWithOwner();

        return $this->actingAs($owner, 'web')->postJson('/app/converter/calculate', ['weight' => $weight, 'from' => $from, 'to' => $to, 'add' => $add]);
    }

    private function grams(string $g): array
    {
        return ['mode' => 'gram', 'gram' => $g];
    }

    public function test_raising_21k_to_22k_adds_pure_gold(): void
    {
        // 2 ana 4 ratti = 1.944 g;  1.944 × (22−21) ÷ (24−22) = 0.972 g = 1 ana 2 ratti = 80 point
        $this->calc(['mode' => 'traditional', 'ana' => '2', 'ratti' => '4'], '21', '22')->assertOk()
            ->assertJsonPath('mode', 'add_gold')
            ->assertJsonPath('add_karat', '24')
            ->assertJsonPath('add.grams', '0.972')
            ->assertJsonPath('add.points', '80')
            ->assertJsonPath('add.text_en', '1 ana 2 ratti')
            ->assertJsonPath('total.grams', '2.916')
            ->assertJsonPath('final_karat', '22.00');
    }

    public function test_24k_cannot_be_reached_by_adding_and_is_answered_as_refining(): void
    {
        // 1 bhori of 22K holds 11.664 × 22/24 = 10.692 g of pure gold and 0.972 g of alloy
        $this->calc($this->grams('11.664'), '22', '24')->assertOk()
            ->assertJsonPath('mode', 'refine')
            ->assertJsonPath('fine.grams', '10.692')
            ->assertJsonPath('remove.grams', '0.972')
            ->assertJsonPath('add.grams', '0')
            ->assertJsonPath('total.grams', '10.692');
    }

    public function test_lowering_the_karat_adds_alloy(): void
    {
        // 11.664 × (22−21) ÷ 21 = 0.555428… → 0.55543 g of alloy
        $this->calc($this->grams('11.664'), '22', '21')->assertOk()
            ->assertJsonPath('mode', 'add_alloy')
            ->assertJsonPath('add.grams', '0.55543')
            ->assertJsonPath('total.grams', '12.21943')
            ->assertJsonPath('final_karat', '21.00');
    }

    public function test_another_karat_can_be_added_instead_of_pure_gold_or_alloy(): void
    {
        // raise 10 g of 18K to 21K with 22K gold: 10 × 3 ÷ 1 = 30 g
        $this->calc($this->grams('10'), '18', '21', '22')->assertOk()->assertJsonPath('add.grams', '30')->assertJsonPath('total.grams', '40');
        // lower 12 g of 22K to 18K with 14K gold: 12 × 4 ÷ 4 = 12 g
        $this->calc($this->grams('12'), '22', '18', '14')->assertOk()->assertJsonPath('mode', 'add_gold')->assertJsonPath('add.grams', '12');
    }

    public function test_the_same_karat_needs_nothing(): void
    {
        $this->calc($this->grams('5'), '22', '22')->assertOk()->assertJsonPath('mode', 'same')->assertJsonPath('total.grams', '5');
    }

    public function test_impossible_or_bad_input_is_refused_with_a_message(): void
    {
        $this->calc($this->grams('0'), '21', '22')->assertStatus(422);
        $this->calc($this->grams('5'), '21', '22', '22')->assertStatus(422); // adding the target karat never reaches it
        $this->calc($this->grams('5'), '22', '18', '20')->assertStatus(422); // adding a higher karat cannot lower it
        $this->calc($this->grams('5'), '25', '22')->assertStatus(422);
        $this->calc($this->grams('5'), '21', '0')->assertStatus(422);
        $this->calc($this->grams('-5'), '21', '22')->assertStatus(422);
        $this->calc($this->grams('abc'), '21', '22')->assertStatus(422);
    }

    public function test_it_needs_the_calculator_permission(): void
    {
        [$shop] = $this->createShopWithOwner();
        $blind = $this->createStaff($shop, ['rates.view']);

        $this->actingAs($blind, 'web')->get('/app/converter')->assertForbidden();
        $this->actingAs($blind, 'web')->postJson('/app/converter/calculate', ['weight' => $this->grams('1'), 'from' => '21', 'to' => '22'])->assertForbidden();
        $this->actingAs($this->createStaff($shop, ['calculator.use']), 'web')->get('/app/converter')->assertOk();
    }
}
