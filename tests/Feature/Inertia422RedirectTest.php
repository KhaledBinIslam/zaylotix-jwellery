<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * bootstrap/app.php's 422 branch — an abort(422, 'বাংলা বার্তা') hit by an INERTIA visit must come back
 * as a redirect with the message in the flash.error toast (the layout shows it), never as Symfony's
 * bare English "Oops! An Error Occurred" page inside Inertia's error modal. Every other caller keeps
 * its exact behaviour — that scoping is what these tests pin down.
 *
 * Uses test-only routes so the handler is verified independently of any feature module.
 */
class Inertia422RedirectTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    private const MESSAGE = 'ইতিমধ্যে একটি শিফট চলছে।';

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['web', 'shop', 'subscription'])->prefix('app/_test')->group(function () {
            Route::post('abort422', fn () => abort(422, self::MESSAGE));
            Route::post('validate', fn (\Illuminate\Http\Request $r) => $r->validate(['amount' => ['required', 'numeric']]));
        });
    }

    public function test_an_inertia_request_hitting_abort_422_gets_the_message_as_a_flash_error(): void
    {
        [, $owner] = $this->createShopWithOwner();

        $this->actingAs($owner, 'web')
            ->post('/app/_test/abort422', [], ['X-Inertia' => 'true'])
            ->assertRedirect()
            ->assertSessionHas('error', self::MESSAGE);
    }

    public function test_a_plain_non_inertia_request_still_gets_a_422_status(): void
    {
        [, $owner] = $this->createShopWithOwner();

        // no X-Inertia header (plain client) — behaviour unchanged, still a raw 422
        $this->actingAs($owner, 'web')->post('/app/_test/abort422')->assertStatus(422);
    }

    public function test_a_json_caller_still_gets_message_json_not_a_redirect(): void
    {
        [, $owner] = $this->createShopWithOwner();

        // fetch()-style caller (Accept: application/json, no X-Inertia) — data.message is what its error handler reads
        $this->actingAs($owner, 'web')
            ->postJson('/app/_test/abort422')
            ->assertStatus(422)
            ->assertJsonPath('message', self::MESSAGE);
    }

    public function test_validation_errors_on_an_inertia_request_keep_their_errors_bag(): void
    {
        [, $owner] = $this->createShopWithOwner();

        // ValidationException is NOT an HttpException — the 422 branch must leave it alone so Inertia
        // keeps receiving field-level errors
        $this->actingAs($owner, 'web')
            ->post('/app/_test/validate', ['amount' => 'not-a-number'], ['X-Inertia' => 'true'])
            ->assertRedirect()
            ->assertSessionHasErrors('amount')
            ->assertSessionMissing('error');
    }
}
