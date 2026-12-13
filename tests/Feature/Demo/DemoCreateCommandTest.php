<?php

namespace Tests\Feature\Demo;

use App\Console\Commands\CreateDemoAccount;
use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\CustomerMessage;
use App\Models\CustomOrder;
use App\Models\Feature;
use App\Models\Invoice;
use App\Models\InvoiceOrnamentLine;
use App\Models\OrnamentProduct;
use App\Models\Item;
use App\Models\Mortgage;
use App\Models\OldGoldTransaction;
use App\Models\Party;
use App\Models\Shop;
use App\Models\StockAdjustment;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\Ledger\LedgerService;
use App\Support\Reports\ReportScope;
use App\Support\Reports\StockReport;
use App\Support\Security\PasswordPolicy;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

class DemoCreateCommandTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    private const PHONE = '01700000000';

    /** @return array{0:int,1:string} exit code and output */
    private function runDemo(array $args = ['--force' => true]): array
    {
        $code = Artisan::call('zaylotix:demo:create', $args + ['--owner-phone' => self::PHONE]);

        return [$code, Artisan::output()];
    }

    /** @return array<string, array{0:string,1:string}> role => [phone, password] */
    private function credentials(string $out): array
    {
        preg_match_all('/^\s+(owner|salesperson|cashier|accountant)\s+(01\d{9})\s+(\S+)\s*$/m', $out, $m, PREG_SET_ORDER);
        $res = [];
        foreach ($m as $r) {
            $res[$r[1]] = [$r[2], $r[3]];
        }

        return $res;
    }

    private function demo(): Shop
    {
        return Shop::withoutGlobalScopes()->where('phone', self::PHONE)->firstOrFail();
    }

    public function test_creates_a_complete_consistent_demo_business(): void
    {
        [$other, $otherOwner] = $this->createShopWithOwner();
        $otherBefore = $other->fresh()->toArray();
        $logBefore = is_file(storage_path('logs/laravel.log')) ? (string) file_get_contents(storage_path('logs/laravel.log')) : '';

        [$code, $out] = $this->runDemo();
        $this->assertSame(0, $code, $out);

        $shop = $this->demo();
        $this->assertSame('demo', $shop->account_type);
        $this->assertSame(CreateDemoAccount::NAME_BN, $shop->name);
        $this->assertTrue((bool) data_get($shop->settings, 'demo.is_demo'));
        $this->assertNull($shop->monthly_fee);
        $this->assertSame(now('Asia/Dhaka')->toDateString(), $shop->subscription_start->toDateString());
        $this->assertSame(now('Asia/Dhaka')->startOfDay()->addMonthsNoOverflow(6)->toDateString(), $shop->subscription_expiry->toDateString());
        $this->assertFalse(Shop::paidAccounts()->whereKey($shop->id)->exists(), 'demo is excluded from revenue stats');

        $branch = Shop::withoutGlobalScopes()->where('parent_shop_id', $shop->id)->firstOrFail();
        $this->assertSame('demo', $branch->account_type);
        foreach (array_keys(CreateDemoAccount::MODULES) as $key) {
            $this->assertTrue(Feature::where('key', $key)->where('category', 'modules')->where('is_active', true)->exists());
            $this->assertTrue($shop->hasFeature($key));
            $this->assertTrue($branch->hasFeature($key));
        }
        $this->assertSame(Feature::where('is_active', true)->count(), $shop->features()->count());

        // credentials: printed once, strong, working
        $creds = $this->credentials($out);
        $this->assertSame(['owner', 'salesperson', 'cashier', 'accountant'], array_keys($creds));
        $this->assertSame(self::PHONE, $creds['owner'][0]);
        foreach ($creds as $role => [$phone, $pw]) {
            $this->assertGreaterThanOrEqual(16, strlen($pw));
            $this->assertTrue(PasswordPolicy::passes($pw), $role);
            $u = User::withoutGlobalScopes()->where('phone', $phone)->firstOrFail();
            $this->assertTrue(Hash::check($pw, $u->password), $role);
            $this->assertSame($shop->id, $u->shop_id);
            $this->assertStringNotContainsString($pw, (string) json_encode(ActivityLog::withoutGlobalScopes()->get()->toArray(), JSON_UNESCAPED_UNICODE));
            $log = is_file(storage_path('logs/laravel.log')) ? (string) file_get_contents(storage_path('logs/laravel.log')) : '';
            $this->assertStringNotContainsString($pw, substr($log, strlen($logBefore)));
        }
        $this->assertSame(3, User::withoutGlobalScopes()->where('shop_id', $shop->id)->where('role', 'staff')->count());
        $this->post('/login', ['login' => self::PHONE, 'password' => $creds['owner'][1]]);
        $this->assertAuthenticatedAs(User::withoutGlobalScopes()->where('phone', self::PHONE)->first(), 'web');

        // volumes
        $ids = [$shop->id, $branch->id];
        $count = fn (string $model) => $model::withoutGlobalScopes()->whereIn('shop_id', $ids)->count();
        $this->assertGreaterThanOrEqual(8, Party::withoutGlobalScopes()->where('shop_id', $shop->id)->where('is_customer', true)->count());
        $this->assertGreaterThanOrEqual(1, Party::withoutGlobalScopes()->where('shop_id', $shop->id)->where('is_customer', true)->where('is_supplier', true)->count());
        $this->assertGreaterThanOrEqual(2, Party::withoutGlobalScopes()->where('shop_id', $shop->id)->where('is_karigar', true)->count());
        $this->assertTrue(Party::withoutGlobalScopes()->where('shop_id', $shop->id)->where('is_customer', true)->pluck('name')->every(fn ($n) => str_starts_with($n, 'ডেমো')));
        $this->assertGreaterThanOrEqual(40, $count(Item::class));
        $this->assertGreaterThanOrEqual(15, $count(Invoice::class));
        $this->assertSame(2, Invoice::withoutGlobalScopes()->whereIn('shop_id', $ids)->where('status', 'cancelled')->count(), 'one gold and one ornament invoice are cancelled');
        // the large sample at the real default scale (docs/jewellery/14_DEMO_ACCOUNT.md)
        $this->assertGreaterThanOrEqual(240, $count(Item::class));
        $this->assertSame(300, OrnamentProduct::withoutGlobalScopes()->where('business_id', $shop->id)->count());
        $pieces = (int) DB::table('ornament_stocks')->where('business_id', $shop->id)->sum('quantity');
        $this->assertGreaterThan(3000, $pieces, 'several thousand ornament pieces');
        $this->assertGreaterThanOrEqual(20, InvoiceOrnamentLine::whereIn('shop_id', $ids)->distinct()->count('invoice_id'));
        $this->assertGreaterThanOrEqual(1, Invoice::withoutGlobalScopes()->whereIn('shop_id', $ids)->whereHas('lines')->whereHas('ornamentLines')->count(), 'a mixed invoice');
        $this->assertGreaterThan(0, DB::table('ornament_stocks')->where('shop_id', $branch->id)->sum('quantity'));
        $this->assertTrue((bool) data_get($shop->fresh()->settings, 'demo.complete'));
        $this->assertTrue($shop->hasFeature('ornaments'));
        $this->assertGreaterThanOrEqual(3, OldGoldTransaction::withoutGlobalScopes()->whereIn('shop_id', $ids)->where('type', 'purchase')->count());
        $this->assertSame(2, $count(Mortgage::class));
        $this->assertSame(2, $count(WorkOrder::class));
        $this->assertSame(2, $count(CustomOrder::class));
        $this->assertSame(1, StockAdjustment::withoutGlobalScopes()->whereIn('shop_id', $ids)->where('status', 'pending')->count());
        $this->assertSame(1, StockTransfer::withoutGlobalScopes()->whereIn('from_shop_id', $ids)->where('status', 'pending')->count());
        $this->assertSame(3, $count(CustomerMessage::class));
        $this->assertSame(0, CustomerMessage::withoutGlobalScopes()->whereIn('shop_id', $ids)->where('status', 'sent')->count());

        // ledger + integrity
        $this->assertSame(0, Artisan::call('zaylotix:ledger:verify'), Artisan::output());
        $this->assertSame(0, Artisan::call('zaylotix:integrity:verify'), Artisan::output());

        Account::flushCache();
        Tenancy::set($shop->id);
        $ledger = new LedgerService;
        $asOf = new \DateTimeImmutable('now', new \DateTimeZone('Asia/Dhaka'));
        $this->assertTrue($ledger->trialBalance($asOf)->isBalanced());
        $this->assertTrue($ledger->balanceSheet($asOf)->isBalanced());
        foreach ([null, $shop->id, $branch->id] as $b) {
            $today = ReportScope::today();
            $scope = ReportScope::make($shop->id, $b, $b === null ? $ids : [$b], now('Asia/Dhaka')->subDays(60)->toDateString(), $today);
            $rec = StockReport::build($scope, $today)['reconciliation'];
            $this->assertTrue($rec['matches'], 'branch '.($b ?? 'all').': '.json_encode($rec));
            $this->assertSame('0.00000', $rec['difference']);
            if ($b === null) {
                $orn = StockReport::build($scope, $today)['ornaments']['reconciliation'];
                $this->assertTrue($orn['matches'], json_encode($orn));
            }
        }
        Tenancy::clear();

        // banner prop
        $this->assertTrue($shop->fresh()->toArrayForUser(User::withoutGlobalScopes()->where('phone', self::PHONE)->first())['is_demo']);
        $this->assertTrue($branch->fresh()->toArrayForUser(null)['is_demo']);
        $this->assertFalse($other->fresh()->toArrayForUser($otherOwner)['is_demo']);

        // the other business is untouched
        $this->assertEquals($otherBefore, $other->fresh()->toArray());
        $this->assertSame(0, Party::withoutGlobalScopes()->where('shop_id', $other->id)->count());
    }

    public function test_refuses_without_force_and_refuses_a_second_run(): void
    {
        [$code, $out] = $this->runDemo(['--no-interaction' => true]);
        $this->assertSame(1, $code);
        $this->assertSame(0, Shop::withoutGlobalScopes()->count());

        $this->assertSame(0, $this->runDemo()[0]);
        $shops = Shop::withoutGlobalScopes()->count();

        [$code, $out] = $this->runDemo(['--force' => true, '--owner-phone' => '01700000099']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('already exists', $out);
        $this->assertSame($shops, Shop::withoutGlobalScopes()->count());
    }

    public function test_refuses_a_phone_that_is_already_used(): void
    {
        $this->createShopWithOwner(['phone' => self::PHONE]);
        [$code, $out] = $this->runDemo();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('already used', $out);
        $this->assertSame(0, Shop::withoutGlobalScopes()->where('account_type', 'demo')->count());
    }
    public function test_two_demo_businesses_side_by_side_are_isolated(): void
    {
        $a = Artisan::call('zaylotix:demo:create', ['--force' => true, '--scale' => 5, '--owner-phone' => '01700000001', '--name' => 'Jorowa House (ডেমো)', '--name-en' => 'Jorowa House (demo)']);
        $this->assertSame(0, $a, Artisan::output());
        $b = Artisan::call('zaylotix:demo:create', ['--force' => true, '--scale' => 5, '--owner-phone' => '01700000002', '--name' => 'New Zarif (ডেমো)', '--name-en' => 'New Zarif (demo)']);
        $this->assertSame(0, $b, Artisan::output());

        $one = Shop::withoutGlobalScopes()->where('phone', '01700000001')->firstOrFail();
        $two = Shop::withoutGlobalScopes()->where('phone', '01700000002')->firstOrFail();
        $this->assertSame('Jorowa House (ডেমো)', $one->name);
        $this->assertSame('New Zarif (demo)', $two->name_en);
        foreach ([$one, $two] as $shop) {
            $this->assertSame('demo', $shop->account_type);
            $this->assertTrue((bool) data_get($shop->settings, 'demo.is_demo'));
            $this->assertTrue((bool) data_get($shop->settings, 'demo.complete'));
            $this->assertTrue($shop->hasFeature('ornaments'));
            $this->assertSame(15, OrnamentProduct::withoutGlobalScopes()->where('business_id', $shop->id)->count());   // 5 % of 300
        }
        // nothing of one business points at the other
        $ids1 = Shop::withoutGlobalScopes()->where('id', $one->id)->orWhere('parent_shop_id', $one->id)->pluck('id')->all();
        $this->assertSame(0, DB::table('ornament_stocks')->where('business_id', $two->id)->whereIn('shop_id', $ids1)->count());
        $this->assertSame(0, DB::table('invoices')->where('business_id', $two->id)->whereIn('shop_id', $ids1)->count());
        $this->assertSame(0, DB::table('items')->where('business_id', $two->id)->whereIn('shop_id', $ids1)->count());
        $this->assertSame(0, Artisan::call('zaylotix:ledger:verify'), Artisan::output());
        $this->assertSame(0, Artisan::call('zaylotix:integrity:verify'), Artisan::output());
        foreach ([$one, $two] as $shop) {
            Account::flushCache();
            Tenancy::set($shop->id);
            $this->assertTrue((new LedgerService)->trialBalance(new \DateTimeImmutable('now', new \DateTimeZone('Asia/Dhaka')))->isBalanced());
            $ids = Shop::withoutGlobalScopes()->where('id', $shop->id)->orWhere('parent_shop_id', $shop->id)->pluck('id')->all();
            $scope = ReportScope::make($shop->id, null, $ids, now('Asia/Dhaka')->subDays(60)->toDateString(), ReportScope::today());
            $report = StockReport::build($scope, ReportScope::today());
            $this->assertTrue($report['reconciliation']['matches']);
            $this->assertTrue($report['ornaments']['reconciliation']['matches'], json_encode($report['ornaments']['reconciliation']));
            Tenancy::clear();
        }

        // the same name again is refused; the same phone too
        $this->assertSame(1, Artisan::call('zaylotix:demo:create', ['--force' => true, '--scale' => 5, '--owner-phone' => '01700000003', '--name' => 'New Zarif (ডেমো)']));
        $this->assertStringContainsString('already exists', Artisan::output());
        $this->assertSame(1, Artisan::call('zaylotix:demo:create', ['--force' => true, '--scale' => 5, '--owner-phone' => '01700000001', '--name' => 'Third (ডেমো)']));
        $this->assertSame(2, Shop::withoutGlobalScopes()->whereNull('parent_shop_id')->where('account_type', 'demo')->count());
    }

    public function test_a_name_without_demo_gets_marked_and_bad_options_are_refused(): void
    {
        $this->assertSame(1, Artisan::call('zaylotix:demo:create', ['--force' => true, '--scale' => 0, '--owner-phone' => '01700000004']));
        $this->assertSame(0, Artisan::call('zaylotix:demo:create', ['--force' => true, '--scale' => 1, '--owner-phone' => '01700000004', '--name' => 'রূপা জুয়েলার্স']), Artisan::output());
        $shop = Shop::withoutGlobalScopes()->where('phone', '01700000004')->firstOrFail();
        $this->assertSame('রূপা জুয়েলার্স (ডেমো)', $shop->name);
        $this->assertSame('রূপা জুয়েলার্স (ডেমো)', $shop->name_en);
    }

    public function test_a_failure_in_the_large_sample_leaves_a_clearly_incomplete_demo(): void
    {
        // the bulk stock runs in short transactions after the base sample: a failure there is reported, not hidden
        \App\Support\Sales\InvoiceService::$afterJournal = function ($invoice) {
            if (DB::table('invoice_ornament_lines')->where('invoice_id', $invoice->id)->exists()) {
                throw new \RuntimeException('simulated failure');
            }
        };
        try {
            $code = Artisan::call('zaylotix:demo:create', ['--force' => true, '--scale' => 2, '--owner-phone' => '01700000005', '--name' => 'Broken (ডেমো)']);
        } finally {
            \App\Support\Sales\InvoiceService::$afterJournal = null;
        }
        $out = Artisan::output();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('did not finish', $out);
        $shop = Shop::withoutGlobalScopes()->where('phone', '01700000005')->firstOrFail();
        $this->assertFalse((bool) data_get($shop->settings, 'demo.complete'));
        $this->assertSame(0, Artisan::call('zaylotix:ledger:verify'), Artisan::output());
        $this->assertSame(1, Artisan::call('zaylotix:demo:create', ['--force' => true, '--scale' => 2, '--owner-phone' => '01700000006', '--name' => 'Broken (ডেমো)']));
        $this->assertStringContainsString('INCOMPLETE', Artisan::output());
    }
}
