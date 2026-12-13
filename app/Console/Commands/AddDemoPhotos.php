<?php

namespace App\Console\Commands;

use App\Models\Shop;
use App\Support\Media\DemoPhotos;
use Illuminate\Console\Command;

/** Adds the sample pictures to demo businesses that already exist. Real shops are never touched. */
class AddDemoPhotos extends Command
{
    protected $signature = 'zaylotix:demo:photos';

    protected $description = 'Add sample product pictures to every demo business (only products that have none).';

    public function handle(): int
    {
        $demos = Shop::withoutGlobalScopes()->whereNull('parent_shop_id')->where('account_type', 'demo')->orderBy('id')->get()
            ->filter(fn (Shop $s) => DemoPhotos::isDemo($s));

        foreach ($demos as $shop) {
            $this->line("#{$shop->id} {$shop->name}: ".DemoPhotos::fill($shop).' picture(s) added');
        }
        if ($demos->isEmpty()) {
            $this->warn('There is no demo business.');
        }

        return self::SUCCESS;
    }
}
