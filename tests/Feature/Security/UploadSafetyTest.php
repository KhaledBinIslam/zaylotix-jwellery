<?php

namespace Tests\Feature\Security;

use App\Models\MortgageItem;
use App\Support\Tenancy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Mortgage\MortgageTestCase;

/**
 * Phase 12: the only customer-data upload (mortgage item photos) validates type and size, lands on the PRIVATE
 * local disk under a random (non-guessable) name, and is only readable through the permission-gated route.
 */
class UploadSafetyTest extends MortgageTestCase
{
    private function payload(array $photo): array
    {
        $in = $this->openInput();
        $in['items'][0]['gross'] = ['mode' => 'gram', 'gram' => '11.664'];
        $in['items'][0] += $photo;

        return $in;
    }

    private function tmp(string $content): string
    {
        $p = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($p, $content);

        return $p;
    }

    private function web($user)
    {
        Tenancy::clear();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    public function test_a_valid_photo_is_stored_privately_under_a_random_name_and_served_only_through_the_gate(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $this->web($this->owner)->post('/app/mortgages', $this->payload(['photo' => UploadedFile::fake()->image('ring.jpg', 50, 50)]))->assertRedirect();
        $item = MortgageItem::withoutGlobalScopes()->firstOrFail();

        $this->assertNotNull($item->photo_path);
        Storage::disk('local')->assertExists($item->photo_path);
        $this->assertSame([], Storage::disk('public')->allFiles(), 'nothing may land on the public disk');
        $this->assertStringNotContainsString('ring', $item->photo_path, 'client file name must not be used');
        $this->assertMatchesRegularExpression('/[A-Za-z0-9]{40}\.(jpg|jpeg)$/', $item->photo_path);

        $noPerm = $this->createStaff($this->shop, ['customers.view']);
        $this->web($noPerm)->get("/app/mortgages/{$item->mortgage_id}/items/{$item->id}/photo")->assertForbidden();
        $this->web($this->owner)->get("/app/mortgages/{$item->mortgage_id}/items/{$item->id}/photo")->assertOk();
    }

    public function test_non_images_svg_and_oversized_files_are_refused(): void
    {
        Storage::fake('local');

        $cases = [
            'php' => UploadedFile::fake()->createWithContent('shell.php', '<?php echo 1;'),
            'svg' => UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            // a REAL UploadedFile (fake() files report a MIME from their name, which would test nothing): content sniffing must win
            'html-as-jpg' => new UploadedFile($this->tmp('<html><script>alert(1)</script></html>'), 'x.jpg', null, null, true),
            'huge' => UploadedFile::fake()->image('big.jpg')->size(5000),
        ];
        foreach ($cases as $name => $file) {
            $res = $this->web($this->owner)->post('/app/mortgages', $this->payload(['photo' => $file]));
            $this->assertTrue(session()->has('errors') && session('errors')->has('items.0.photo'), "{$name} upload was not refused: status ".$res->getStatusCode());
        }

        $this->assertSame(0, MortgageItem::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
