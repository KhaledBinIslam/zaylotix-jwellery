<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Feature;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\Party;
use App\Models\Purity;
use App\Models\Shop;
use App\Models\User;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Gold\RateBook;
use App\Support\Halkhata\Halkhata;
use App\Support\Inventory\StockService;
use App\Support\Karigar\KarigarService;
use App\Support\Ledger\LedgerService;
use App\Support\LedgerScreens\KhataBook;
use App\Support\LedgerScreens\LedgerActions;
use App\Support\Math\Decimal;
use App\Support\Mortgage\MortgageService;
use App\Support\OldGold\OldGoldService;
use App\Support\Ornaments\OrnamentService;
use App\Support\Orders\OrderService;
use App\Support\Safety\DatabaseGuard;
use App\Support\Safety\DatabaseSafetyException;
use App\Support\Sales\InvoiceService;
use App\Support\Security\PasswordPolicy;
use App\Support\ShopProvisioner;
use App\Support\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates ONE clearly-marked demo business (main shop + one branch) with every module granted and a small but rich set of
 * SAMPLE data, made only through the real services (so every journal balances and every invariant holds).
 * See docs/jewellery/14_DEMO_ACCOUNT.md.
 *
 * Safety: DatabaseGuard first; needs --force or an interactive yes; refuses when a demo business already exists or the
 * phone is taken (there is deliberately NO --replace: the history tables are append-only, so a demo with history can
 * only be deactivated, never deleted). Never reads or writes any other business. Passwords are generated, printed ONCE
 * and stored only as hashes.
 *
 * Dates: rates, ledger openings/collections, khata entries, mortgages, karigar and custom-order steps take an accounting
 * date and are spread over the last ~6 weeks. Stock receipts, invoices and old-gold purchases have no date input in their
 * services, so they are dated TODAY (the clock is never faked).
 */
class CreateDemoAccount extends Command
{
    protected $signature = 'zaylotix:demo:create
        {--name= : Shop name in Bangla (default ডেমো জুয়েলার্স); "ডেমো" is added if missing}
        {--name-en= : Shop name in English (default: Demo Jewellers (sample data), or the Bangla name)}
        {--owner-phone=01700000000 : Sign-in phone of the demo owner (must be unused)}
        {--months=6 : Subscription length in months}
        {--scale=100 : (testing) percent of the large sample stock to create, 1-100}
        {--force : Do not ask for confirmation}';

    protected $description = 'Create a demo jewellery business (all features, sample data, clearly marked) for trying the product.';

    public const NAME_BN = 'ডেমো জুয়েলার্স';

    public const NAME_EN = 'Demo Jewellers (sample data)';

    public const RATE_NOTE = 'ডেমো রেট, বাজারদর নয়';

    /** Module features this command makes sure exist in the catalogue. */
    public const MODULES = [
        'mortgage' => ['বন্ধক', 'Mortgage'],
        'karigar' => ['কারিগর', 'Karigar'],
        'custom_orders' => ['অর্ডার', 'Custom orders'],
        'ornaments' => ['অর্নামেন্টস', 'Ornaments'],
    ];

    /** Large sample volumes at --scale=100 (on top of the 40 base pieces). */
    public const BULK_GOLD = 210;

    public const BULK_ORNAMENTS = 300;

    public const BULK_ORNAMENT_INVOICES = 24;

    private const CHUNK = 25;

    private string $nameBn = self::NAME_BN;

    private string $nameEn = self::NAME_EN;

    /** @var list<int> bulk gold pieces still at the main shop (for mixed invoices) */
    private array $bulkGold = [];

    /** @var list<int> ornament product ids */
    private array $ornaments = [];

    private Shop $shop;

    private Shop $branch;

    private User $owner;

    /** @var array<string, User> */
    private array $staff = [];

    /** @var list<Party> */
    private array $customers = [];

    /** @var list<Party> */
    private array $suppliers = [];

    /** @var list<Party> */
    private array $karigars = [];

    /** @var list<Item> */
    private array $items = [];

    public function handle(): int
    {
        $connection = (string) config('database.default');
        $config = (array) config("database.connections.{$connection}");
        try {
            DatabaseGuard::assert((string) ($config['driver'] ?? $connection), $config['database'] ?? null, $connection);
        } catch (DatabaseSafetyException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $phone = trim((string) $this->option('owner-phone'));
        $months = (int) $this->option('months');
        $scale = (int) $this->option('scale');
        if ($scale < 1 || $scale > 100) {
            $this->error('--scale must be between 1 and 100.');

            return self::FAILURE;
        }
        $givenBn = trim((string) $this->option('name'));
        $givenEn = trim((string) $this->option('name-en'));
        if (mb_strlen($givenBn) > 120 || mb_strlen($givenEn) > 120) {
            $this->error('--name and --name-en take at most 120 characters.');

            return self::FAILURE;
        }
        $this->nameBn = $givenBn === '' ? self::NAME_BN : (str_contains($givenBn, 'ডেমো') ? $givenBn : $givenBn.' (ডেমো)');
        $this->nameEn = $givenEn !== '' ? (stripos($givenEn, 'demo') !== false ? $givenEn : $givenEn.' (demo)') : ($givenBn === '' ? self::NAME_EN : $this->nameBn);
        if (! preg_match('/^01\d{9}$/', $phone)) {
            $this->error('--owner-phone must be a Bangladeshi mobile number like 01700000000.');

            return self::FAILURE;
        }
        if ($months < 1 || $months > 24) {
            $this->error('--months must be between 1 and 24.');

            return self::FAILURE;
        }

        if ($existing = self::existingDemo($this->nameBn)) {
            $state = data_get($existing->settings, 'demo.complete', true) ? '' : ' (INCOMPLETE: an earlier run failed part-way)';
            $this->error("A demo business with this name already exists: {$existing->name} (#{$existing->id}){$state}.");
            $this->line('There is no --replace: its history (invoices, journals, stock movements…) is append-only and cannot be deleted.');
            $this->line('Use another --name, or deactivate it from the Admin console.');

            return self::FAILURE;
        }
        if (Shop::withoutGlobalScopes()->where('phone', $phone)->exists() || User::withoutGlobalScopes()->where('phone', $phone)->exists()) {
            $this->error("The phone {$phone} is already used by another account. Pass a different --owner-phone.");

            return self::FAILURE;
        }

        if (! $this->option('force')) {
            if (! $this->input->isInteractive() || ! $this->confirm('Create the demo business "'.$this->nameEn."\" with sample data in '".($config['database'] ?? '?')."'?", false)) {
                $this->warn('Cancelled (pass --force to run without asking). Nothing was changed.');

                return self::FAILURE;
            }
        }

        $passwords = [];
        $started = microtime(true);
        $base = false;
        try {
            // 1) the business, people and the small rich sample: ONE transaction (any failure leaves nothing behind)
            $this->line('Creating the demo business and the base sample…');
            DB::transaction(function () use ($phone, $months, &$passwords) {
                $passwords = $this->build($phone, $months);
            });
            $base = true;
            // 2) the large stock and the extra invoices: many SHORT transactions (no transaction MariaDB has to hold for minutes)
            $this->bulk($scale);
            $this->line('  sample pictures: '.\App\Support\Media\DemoPhotos::fill($this->shop->fresh()));
            $this->markComplete();
        } catch (\Throwable $e) {
            if ($base) {
                $this->error('The demo business '.$this->nameEn." (#{$this->shop->id}) was created, but the large sample did not finish: ".$e->getMessage());
                $this->line('It is marked settings.demo.complete = false (the Admin console and a second run show it as INCOMPLETE).');
                $this->line('Its records are consistent (every step that finished posted balanced journals), but the sample is partial.');
                $this->line('What to do: deactivate it from the Admin console, then run again with another --owner-phone and --name.');
            } else {
                $this->error('Creating the demo failed and nothing was changed: '.$e->getMessage());
            }

            return self::FAILURE;
        } finally {
            Auth::guard('web')->forgetUser();
            Tenancy::clear();
        }

        $this->info('Demo business created: '.$this->nameEn." (#{$this->shop->id}), branch #{$this->branch->id}, in ".round(microtime(true) - $started).' s.');
        $this->line('Subscription: '.$this->shop->subscription_start->toDateString().' → '.$this->shop->subscription_expiry->toDateString().' (account type demo, excluded from revenue stats).');
        $this->line('Sign in at '.url('/login').' with the phone and password below. Passwords are shown ONCE and stored only as hashes:');
        foreach ($passwords as [$role, $p, $pw]) {
            $this->line(sprintf('  %-12s %s  %s', $role, $p, $pw));
        }

        return self::SUCCESS;
    }

    /** An existing demo business (main shop) with this name, if any. Several demos may exist side by side. */
    public static function existingDemo(string $name = self::NAME_BN): ?Shop
    {
        return Shop::withoutGlobalScopes()->whereNull('parent_shop_id')->where('account_type', 'demo')->where('name', $name)->get()
            ->first(fn (Shop $s) => (bool) data_get($s->settings, 'demo.is_demo'));
    }

    public static function generatePassword(): string
    {
        do {
            $pw = Str::password(20, symbols: false).'#'.random_int(10, 99);
        } while (! PasswordPolicy::passes($pw) || ! preg_match('/[a-z]/', $pw) || ! preg_match('/[A-Z]/', $pw) || ! preg_match('/\d/', $pw));

        return $pw;
    }

    // ================================================================== build

    /** @return list<array{0:string,1:string,2:string}> */
    private function build(string $phone, int $months): array
    {
        Account::flushCache();
        // a command instance can be run more than once in one process (Artisan::call): start from a clean slate
        $this->staff = $this->customers = $this->suppliers = $this->karigars = $this->items = $this->bulkGold = $this->ornaments = [];
        $today = now('Asia/Dhaka')->startOfDay();

        foreach (self::MODULES as $key => [$bn, $en]) {
            Feature::firstOrCreate(['key' => $key], ['label_bn' => $bn, 'label_en' => $en, 'category' => 'modules', 'is_active' => true]);
        }
        $featureKeys = Feature::where('is_active', true)->pluck('key')->all();

        $ownerPw = self::generatePassword();
        $this->shop = ShopProvisioner::provisionKeepingTenancy([
            'name' => $this->nameBn, 'name_en' => $this->nameEn, 'phone' => $phone, 'owner_name' => 'ডেমো মালিক',
            'area' => 'ডেমো এলাকা', 'address' => 'ডেমো ঠিকানা (নমুনা তথ্য)', 'lang' => 'bn',
            'plan' => 'trial', 'account_type' => 'demo', 'monthly_fee' => null, 'staff_limit' => 5, 'status' => 'active',
            'subscription_start' => $today->toDateString(), 'subscription_expiry' => $today->copy()->addMonthsNoOverflow($months)->toDateString(),
            'onboarded_at' => now(),
            'settings' => [
                'demo' => ['is_demo' => true, 'complete' => false, 'created_at' => now()->toIso8601String(), 'vat_note' => 'ডেমো সেটিং: ভ্যাট ৫% (সব কিছুর ওপর), ১০ টাকায় রাউন্ড'],
                'pricing' => ['vat_rate' => '5', 'vat_base' => 'all', 'round_step' => '10'],
                'oldgold' => ['deduction_percent' => '5'],
                'inventory' => ['require_adjust_approval' => true],
            ],
        ], 'ডেমো মালিক', $phone, null, $ownerPw, $featureKeys);
        $this->owner = User::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('role', 'owner')->firstOrFail();

        $this->branch = Shop::create([
            'parent_shop_id' => $this->shop->id, 'name' => $this->nameBn.' — ডেমো শাখা', 'name_en' => $this->nameEn.' — demo branch',
            'phone' => $this->freePhone('0170000'), 'owner_name' => 'ডেমো মালিক', 'area' => 'ডেমো এলাকা ২', 'lang' => 'bn',
            'plan' => 'trial', 'account_type' => 'demo', 'status' => 'active',
            'subscription_start' => $this->shop->subscription_start, 'subscription_expiry' => $this->shop->subscription_expiry,
        ]);
        $this->branch->features()->sync($this->shop->features()->pluck('features.id'));

        $passwords = [['owner', $phone, $ownerPw]];
        $this->as($this->owner);
        foreach (['salesperson' => 'ডেমো বিক্রয়কর্মী', 'cashier' => 'ডেমো ক্যাশিয়ার', 'accountant' => 'ডেমো হিসাবরক্ষক'] as $preset => $name) {
            $pw = self::generatePassword();
            $p = $this->freePhone('0170001');
            $this->staff[$preset] = User::create([
                'shop_id' => $this->shop->id, 'name' => $name, 'phone' => $p, 'password' => $pw, 'role' => 'staff',
                'position' => $preset, 'permissions' => array_values(array_unique(config("staff_roles.{$preset}.permissions", []))),
                'lang' => 'bn', 'is_active' => true,
            ]);
            $passwords[] = [$preset, $p, $pw];
        }

        $this->rates($today);
        $this->parties($today);
        $this->stock();
        $this->ledgerAndKhata($today);
        $this->karigarWork($today);
        $this->mortgages($today);
        $this->sales();
        $this->oldGold();
        $this->orders($today);
        $this->pendingWork();
        $this->reminders();
        $this->closeDay($today->copy()->subDays(15)->toDateString());

        return $passwords;
    }

    // ================================================================== helpers

    private function as(User $user, ?Shop $at = null): void
    {
        Auth::guard('web')->setUser($user);
        Tenancy::set(($at ?? $this->shop)->id);
    }

    private function freePhone(string $prefix): string
    {
        for ($i = 0; $i < 10000; $i++) {
            $p = $prefix.str_pad((string) random_int(0, 9999), 11 - strlen($prefix), '0', STR_PAD_LEFT);
            if (! Shop::withoutGlobalScopes()->where('phone', $p)->exists() && ! User::withoutGlobalScopes()->where('phone', $p)->exists()) {
                return $p;
            }
        }
        throw new \RuntimeException('No free phone number found.');
    }

    private function purity(string $code): int
    {
        return (int) Purity::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('code', $code)->value('id');
    }

    private function category(string $code): int
    {
        return (int) ItemCategory::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('code', $code)->value('id');
    }

    private function uuid(): string
    {
        return (string) Str::uuid();
    }

    private static function bn(int $n): string
    {
        return strtr((string) $n, ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯']);
    }

    private function grandTotal(array $items): Decimal
    {
        return Decimal::of(InvoiceService::quote(['items' => $items])['totals']['grand_total']);
    }

    // ================================================================== sample data

    private function rates(Carbon $today): void
    {
        $this->as($this->owner);
        // SAMPLE values per bhori (11.664 g) — not market rates
        $rounds = [
            42 => ['24K' => '126500', '22K' => '116000', '21K' => '110500', '18K' => '95000'],
            28 => ['24K' => '127800', '22K' => '117200', '21K' => '111800', '18K' => '96000'],
            14 => ['24K' => '128400', '22K' => '117800', '21K' => '112300', '18K' => '96500'],
            1 => ['24K' => '128700', '22K' => '118000', '21K' => '112500', '18K' => '96700'],
        ];
        foreach ($rounds as $daysAgo => $byCode) {
            $rates = [];
            foreach ($byCode as $code => $r) {
                $rates[$this->purity($code)] = $r;
            }
            $created = RateBook::submit($this->owner, $rates, $today->copy()->subDays($daysAgo)->setTime(10, 30), note: self::RATE_NOTE);
            foreach ($created as $rate) {
                if ($rate->status !== 'approved') {
                    RateBook::approve($rate, $this->owner);
                }
            }
        }
    }

    private function parties(Carbon $today): void
    {
        $this->as($this->owner);
        for ($i = 1; $i <= 8; $i++) {
            $attrs = [
                'name' => 'ডেমো গ্রাহক '.self::bn($i), 'name_en' => "Demo Customer {$i}", 'phone' => '0190000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'area' => 'ডেমো এলাকা', 'notes' => 'নমুনা তথ্য', 'is_customer' => true, 'is_active' => true,
            ];
            if (in_array($i, [1, 4], true)) {
                $attrs['birthday'] = $today->copy()->addDays(3 * $i)->subYears(30 + $i)->toDateString();
            }
            if (in_array($i, [2, 4], true)) {
                $attrs['anniversary'] = $today->copy()->addDays(5 * $i)->subYears(8)->toDateString();
            }
            if ($i === 8) {
                $attrs['is_supplier'] = true;   // both customer and supplier
                $attrs['notes'] = 'নমুনা: ক্রেতা ও সরবরাহকারী দুটোই';
            }
            $this->customers[] = Party::create($attrs);
        }
        for ($i = 1; $i <= 2; $i++) {
            $this->suppliers[] = Party::create(['name' => 'ডেমো সরবরাহকারী '.self::bn($i), 'name_en' => "Demo Supplier {$i}", 'phone' => '0190001'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'is_supplier' => true, 'is_active' => true]);
            $this->karigars[] = Party::create(['name' => 'ডেমো কারিগর '.self::bn($i), 'name_en' => "Demo Karigar {$i}", 'phone' => '0190002'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'is_karigar' => true, 'is_active' => true]);
        }
    }

    private function stock(): void
    {
        $this->as($this->owner);
        $cats = [['ring', 'আংটি', 'Ring'], ['necklace', 'হার', 'Necklace'], ['bangle', 'চুড়ি', 'Bangle'], ['chain', 'চেইন', 'Chain'],
            ['earring', 'কানের দুল', 'Earring'], ['pendant', 'লকেট', 'Pendant'], ['bracelet', 'ব্রেসলেট', 'Bracelet'], ['anklet', 'নূপুর', 'Anklet']];
        $purities = ['22K', '22K', '21K', '18K', '24K'];
        $weights = ['3.888', '5.832', '7.776', '11.664', '4.665', '9.331', '2.916', '15.552'];
        for ($i = 0; $i < 40; $i++) {
            [$code, $bn, $en] = $cats[$i % count($cats)];
            $n = $i + 1;
            $attrs = [
                'category_id' => $this->category($code), 'purity_id' => $this->purity($purities[$i % count($purities)]),
                'gross_weight' => $weights[$i % count($weights)], 'name_bn' => "ডেমো {$bn} ".self::bn($n), 'name_en' => "Demo {$en} {$n}",
                'notes' => 'নমুনা তথ্য',
            ];
            $attrs += $i % 2 === 0 ? ['making_type' => 'fixed', 'making_value' => (string) (1200 + 100 * ($i % 5))]
                : ['making_type' => 'per_gram', 'making_value' => '250', 'wastage_type' => 'percent', 'wastage_value' => '8'];
            if (in_array($i, [5, 17], true)) {   // two pieces with stones
                $attrs['stone_weight'] = '0.5';
                $attrs['stone_charge'] = '3500';
            }
            if ($i < 24) {
                $attrs['source'] = 'opening';
                $attrs['cost_price'] = (string) (8000 * ($i % 6 + 3));
            } else {
                $attrs['source'] = 'purchase';
                $attrs['cost_price'] = (string) (9000 * ($i % 5 + 4));
                $attrs['paid_with'] = $i % 3 === 0 ? 'credit' : ($i % 3 === 1 ? 'cash' : 'bank');
                $attrs['supplier_party_id'] = $this->suppliers[$i % 2]->id;
                if ($i === 39) {
                    $attrs['supplier_party_id'] = $this->customers[7]->id;   // the customer who also supplies
                }
            }
            $this->items[] = StockService::receive($attrs, $this->owner->id);
        }

        // four pieces to the branch (accepted there)
        foreach ([36, 37, 38, 39] as $idx) {
            $this->as($this->owner);
            $t = StockService::requestTransfer($this->items[$idx]->fresh(), $this->branch->id, 'ডেমো স্থানান্তর', $this->owner->id);
            $this->as($this->owner, $this->branch);
            StockService::acceptTransfer($t->fresh(), $this->owner->id);
        }
        $this->as($this->owner);
    }

    private function ledgerAndKhata(Carbon $today): void
    {
        $this->as($this->owner);
        $actions = new LedgerActions(new LedgerService);
        $d = fn (int $n) => $today->copy()->subDays($n)->toDateString();

        // brought-forward dues and a collection
        $actions->opening($this->customers[2], ['kind' => 'money', 'side' => 'owes_shop', 'amount' => '25000', 'date' => $d(40)], $this->owner);
        $actions->opening($this->customers[5], ['kind' => 'money', 'side' => 'owes_shop', 'amount' => '12500.50', 'date' => $d(38)], $this->owner);
        $actions->collect($this->customers[2], ['client_uuid' => $this->uuid(), 'date' => $d(20), 'amount' => '10000', 'method' => 'cash', 'memo' => 'ডেমো আদায়'], $this->owner);
        $actions->collect($this->customers[5], ['client_uuid' => $this->uuid(), 'date' => $d(9), 'amount' => '2500', 'method' => 'bkash'], $this->owner);
        // a customer leaves gold on deposit
        $actions->collect($this->customers[3], ['client_uuid' => $this->uuid(), 'date' => $d(18), 'gold' => [['kind' => 'deposit', 'purity_id' => $this->purity('22K'), 'weight' => '5.832']]], $this->owner);

        // opening cash and bank brought forward
        $actions->manual(['client_uuid' => $this->uuid(), 'date' => $d(42), 'reason' => 'ডেমো: প্রারম্ভিক নগদ ও ব্যাংক জের (নমুনা)', 'money' => [
            ['account_id' => Account::bySystemKey(T::CASH_IN_HAND)->id, 'debit' => '300000'],
            ['account_id' => Account::bySystemKey(T::BANK)->id, 'debit' => '1500000'],
            ['account_id' => Account::bySystemKey(T::BKASH)->id, 'debit' => '50000'],
            ['account_id' => Account::bySystemKey(T::OPENING_BALANCE_EQUITY)->id, 'credit' => '1850000'],
        ]], $this->owner);

        // raw 22K gold bought by bank transfer (needed to issue gold to a karigar): a manual journal, balanced in money and gold
        $actions->manual(['client_uuid' => $this->uuid(), 'date' => $d(41), 'reason' => 'ডেমো: কাঁচা সোনা ক্রয় (নমুনা)', 'money' => [
            ['account_id' => Account::bySystemKey(T::INVENTORY_VALUATION)->id, 'debit' => '480000'],
            ['account_id' => Account::bySystemKey(T::BANK)->id, 'credit' => '480000'],
        ], 'gold' => [
            ['account_id' => Account::bySystemKey(T::GOLD_STOCK)->id, 'direction' => 'in', 'purity_id' => $this->purity('22K'), 'weight' => '50', 'fine' => '45.83333'],
            ['account_id' => Account::bySystemKey(T::GOLD_PURCHASED)->id, 'direction' => 'out', 'purity_id' => $this->purity('22K'), 'weight' => '50', 'fine' => '45.83333'],
        ]], $this->owner);

        // daily khata
        $entries = [
            [35, 'expense', 'rent', 'cash', '15000', 'ডেমো দোকান ভাড়া'],
            [30, 'expense', 'salary', 'cash', '18000', 'ডেমো কর্মচারী বেতন'],
            [21, 'expense', 'utilities', 'bkash', '3200.50', 'ডেমো বিদ্যুৎ বিল'],
            [15, 'income', null, 'cash', '1500', 'ডেমো মেরামত আয়'],
            [15, 'expense', 'other', 'cash', '450', 'ডেমো চা-নাস্তা'],
            [6, 'income', null, 'cash', '800', 'ডেমো পালিশ আয়'],
        ];
        foreach ($entries as [$ago, $type, $cat, $method, $amount, $memo]) {
            $actions->khataEntry(array_filter(['client_uuid' => $this->uuid(), 'date' => $d($ago), 'type' => $type, 'category' => $cat, 'method' => $method, 'amount' => $amount, 'memo' => $memo]), $this->owner);
        }
    }

    private function karigarWork(Carbon $today): void
    {
        $this->as($this->owner);
        $d = fn (int $n) => $today->copy()->subDays($n)->toDateString();
        $p22 = $this->purity('22K');

        $done = KarigarService::createOrder(['client_uuid' => $this->uuid(), 'party_id' => $this->karigars[0]->id, 'description' => 'ডেমো: ২টি চুড়ি তৈরি',
            'order_date' => $d(30), 'wage_type' => 'per_gram', 'wage_value' => '150', 'allowed_wastage_percent' => '2'], $this->owner);
        KarigarService::issueGold($done->fresh(), ['client_uuid' => $this->uuid(), 'date' => $d(29), 'purity_id' => $p22, 'weight' => '20'], $this->owner);
        KarigarService::receive($done->fresh(), ['client_uuid' => $this->uuid(), 'date' => $d(22), 'lines' => [[
            'kind' => 'finished', 'purity_id' => $p22, 'gross' => '19.8', 'description' => 'ডেমো চুড়ি জোড়া',
            'to_stock' => true, 'category_id' => $this->category('bangle'), 'name_bn' => 'ডেমো কারিগরের চুড়ি', 'name_en' => 'Demo karigar bangles',
        ]]], $this->owner);
        KarigarService::complete($done->fresh(), ['date' => $d(22)], $this->owner);   // wastage 0.2 g = 1 % (limit 2 %)
        KarigarService::payWage($done->fresh(), ['client_uuid' => $this->uuid(), 'date' => $d(20), 'amount' => '2000', 'method' => 'cash'], $this->owner);

        $open = KarigarService::createOrder(['client_uuid' => $this->uuid(), 'party_id' => $this->karigars[1]->id, 'description' => 'ডেমো: একটি হার (চলমান)',
            'order_date' => $d(7), 'wage_type' => 'per_piece', 'wage_value' => '3000', 'allowed_wastage_percent' => '2.5'], $this->owner);
        KarigarService::issueGold($open->fresh(), ['client_uuid' => $this->uuid(), 'date' => $d(6), 'purity_id' => $p22, 'weight' => '12'], $this->owner);
    }

    private function mortgages(Carbon $today): void
    {
        $this->as($this->owner);
        $d = fn (int $n) => $today->copy()->subDays($n)->toDateString();
        $policy = ['interest_method' => 'simple_on_outstanding', 'monthly_rate_percent' => '2', 'day_count' => 'thirty_day_month', 'allocation' => 'interest_first'];

        $active = MortgageService::open($policy + ['client_uuid' => $this->uuid(), 'party_id' => $this->customers[4]->id,
            'start_date' => $d(40), 'maturity_date' => $today->copy()->addDays(50)->toDateString(), 'principal' => '40000', 'disbursed_via' => 'cash',
            'items' => [['description' => 'ডেমো বন্ধকী চুড়ি', 'purity_id' => $this->purity('22K'), 'gross' => '11.664', 'appraised_value' => '110000']]], $this->owner);
        MortgageService::accrue($active->fresh(), $d(10), $this->owner);

        $redeemed = MortgageService::open($policy + ['client_uuid' => $this->uuid(), 'party_id' => $this->customers[6]->id,
            'start_date' => $d(36), 'maturity_date' => $today->copy()->addDays(54)->toDateString(), 'principal' => '20000', 'disbursed_via' => 'cash',
            'items' => [['description' => 'ডেমো বন্ধকী আংটি', 'purity_id' => $this->purity('21K'), 'gross' => '5.832', 'appraised_value' => '50000']]], $this->owner);
        $payoff = MortgageService::statement($redeemed->fresh(), $d(6))->totalPayableToRedeem->toScale(2);
        MortgageService::redeem($redeemed->fresh(), ['client_uuid' => $this->uuid(), 'date' => $d(6), 'amount' => $payoff, 'method' => 'cash'], $this->owner);
    }

    private function sales(): void
    {
        $c = $this->customers;
        $it = fn (int $i) => $this->items[$i]->id;
        $issue = function (array $input, ?User $by = null, ?Shop $at = null): Invoice {
            $this->as($by ?? $this->owner, $at);

            return InvoiceService::issue($input + ['client_uuid' => $this->uuid()], $by ?? $this->owner);
        };
        $full = fn (array $items, string $method = 'cash') => [['method' => $method, 'amount' => $this->grandTotal($items)->toScale(2)]];

        // simple cash / bKash / card sales (two by the salesperson)
        foreach ([[0, 'cash', null], [1, 'bkash', 0], [2, 'cash', 1], [3, 'card', null], [4, 'nagad', 2]] as [$i, $m, $party]) {
            $items = [['item_id' => $it($i)]];
            $this->as($this->owner);
            $by = in_array($i, [0, 2], true) ? $this->staff['salesperson'] : null;
            $issue(['items' => $items, 'party_id' => $party === null ? null : $c[$party]->id, 'payments' => $full($items, $m)], $by);
        }
        // discounts
        foreach ([[5, '500', 3], [6, '1000', 4]] as [$i, $disc, $party]) {
            $items = [['item_id' => $it($i), 'discount' => $disc]];
            $this->as($this->owner);
            $issue(['items' => $items, 'party_id' => $c[$party]->id, 'payments' => $full($items)]);
        }
        // split cash + bKash, two pieces
        $items = [['item_id' => $it(7)], ['item_id' => $it(8)]];
        $this->as($this->owner);
        $g = $this->grandTotal($items);
        $issue(['items' => $items, 'party_id' => $c[5]->id, 'payments' => [['method' => 'cash', 'amount' => '50000'], ['method' => 'bkash', 'amount' => $g->sub('50000')->toScale(2)]]]);
        // on credit, with a due left
        $items = [['item_id' => $it(9)]];
        $this->as($this->owner);
        $g = $this->grandTotal($items);
        $credit = $issue(['items' => $items, 'party_id' => $c[0]->id, 'payments' => [['method' => 'cash', 'amount' => $g->sub('20000')->toScale(2)]]]);
        // with an old-gold exchange
        $items = [['item_id' => $it(10)]];
        $old = ['lines' => [['purity_id' => $this->purity('21K'), 'gross_weight' => '2.5', 'stone_weight' => '0']]];
        $this->as($this->owner);
        $g = $this->grandTotal($items);
        $oldValue = OldGoldService::quote($old)['totals']['total_value'];
        $issue(['items' => $items, 'party_id' => $c[1]->id, 'payments' => [['method' => 'cash', 'amount' => $g->sub($oldValue)->toScale(2)]], 'old_gold' => $old]);
        // more ordinary sales
        foreach ([[11, 'bank', 6], [12, 'cash', null], [13, 'cash', 7]] as [$i, $m, $party]) {
            $items = [['item_id' => $it($i)]];
            $this->as($this->owner);
            $issue(['items' => $items, 'party_id' => $party === null ? null : $c[$party]->id, 'payments' => $full($items, $m)]);
        }
        // one that is cancelled (the piece returns to stock, the journal is reversed)
        $items = [['item_id' => $it(14)]];
        $this->as($this->owner);
        $cancelled = $issue(['items' => $items, 'party_id' => $c[2]->id, 'payments' => $full($items)]);
        $this->as($this->owner);
        InvoiceService::cancel($cancelled->fresh(), 'ডেমো: ভুল গহনা বিল করা হয়েছিল', $this->owner);
        // one sale at the branch
        $items = [['item_id' => $it(36)]];
        $this->as($this->owner, $this->branch);
        $issue(['items' => $items, 'party_id' => $c[3]->id, 'payments' => $full($items)], null, $this->branch);

        // part of the credit due is collected later the same day
        $this->as($this->owner);
        (new LedgerActions(new LedgerService))->collect($c[0], ['client_uuid' => $this->uuid(), 'date' => LedgerActions::today(), 'amount' => '5000', 'method' => 'cash', 'memo' => "ডেমো: {$credit->number} বাকির আংশিক"], $this->owner);
    }

    private function oldGold(): void
    {
        foreach ([[1, '21K', '7.776', '0', 'cash'], [5, '22K', '11.664', '0.3', 'bank'], [6, '18K', '4.665', '0', 'bkash']] as [$ci, $code, $gross, $stone, $m]) {
            $this->as($this->owner);
            $input = ['lines' => [['purity_id' => $this->purity($code), 'gross_weight' => $gross, 'stone_weight' => $stone]]];
            $value = OldGoldService::quote($input)['totals']['total_value'];
            OldGoldService::purchase($input + ['client_uuid' => $this->uuid(), 'party_id' => $this->customers[$ci]->id, 'payments' => [['method' => $m, 'amount' => (string) $value]]], $this->owner);
        }
    }

    private function orders(Carbon $today): void
    {
        $this->as($this->owner);
        $d = fn (int $n) => $today->copy()->subDays($n)->toDateString();

        $open = OrderService::create(['client_uuid' => $this->uuid(), 'party_id' => $this->customers[0]->id, 'description' => 'ডেমো: বিয়ের হার, ফুলের নকশা',
            'order_date' => $d(12), 'promised_date' => $today->copy()->addDays(20)->toDateString(), 'purity_id' => $this->purity('22K'), 'weight_min' => '20', 'weight_max' => '24'], $this->owner);
        OrderService::receiveAdvance($open->fresh(), ['client_uuid' => $this->uuid(), 'date' => $d(12), 'amount' => '50000', 'method' => 'cash'], $this->owner);

        $piece = $this->items[15];
        $delivered = OrderService::create(['client_uuid' => $this->uuid(), 'party_id' => $this->customers[4]->id, 'description' => 'ডেমো: নাম লেখা লকেট',
            'order_date' => $d(25), 'promised_date' => $d(2), 'purity_id' => $piece->purity_id, 'weight_min' => '5', 'weight_max' => '12'], $this->owner);
        OrderService::receiveAdvance($delivered->fresh(), ['client_uuid' => $this->uuid(), 'date' => $d(24), 'amount' => '20000', 'method' => 'bkash'], $this->owner);
        OrderService::markReady($delivered->fresh(), ['date' => $d(3)], $this->owner);
        $items = [['item_id' => $piece->id]];
        $rest = $this->grandTotal($items)->sub('20000')->toScale(2);
        OrderService::deliver($delivered->fresh(), ['client_uuid' => $this->uuid(), 'items' => $items, 'payments' => [['method' => 'cash', 'amount' => $rest]]], $this->owner);
    }

    private function pendingWork(): void
    {
        // a stock adjustment waiting for the owner's approval (requested by the owner: with approval on, not self-approvable)
        $this->as($this->owner);
        StockService::requestAdjustment($this->items[20]->fresh(), ['gross_weight' => (string) Decimal::of($this->items[20]->gross_weight)->add('0.05')->toScale(3)], 'ডেমো: আবার ওজন করে সামান্য বেশি পাওয়া গেছে', $this->owner->id);
        // a transfer to the branch not yet accepted
        $this->as($this->owner);
        StockService::requestTransfer($this->items[21]->fresh(), $this->branch->id, 'ডেমো: অপেক্ষমাণ স্থানান্তর', $this->owner->id);
    }

    private function reminders(): void
    {
        // logged as "copied" — nothing is ever sent from the demo
        foreach ([[0, 'reminder'], [2, 'reminder'], [3, 'birthday']] as [$ci, $purpose]) {
            $this->as($this->owner);
            $p = $this->customers[$ci];
            Halkhata::log($p, $this->owner, $purpose, 'copied', 'default', "প্রিয় {$p->name}, এটি একটি ডেমো বার্তা (নমুনা তথ্য) — ".$this->nameBn, $p->phone, 'copied');
        }
    }

    private function closeDay(string $date): void
    {
        $this->as($this->owner);
        $ledger = new LedgerService;
        $closing = (new KhataBook($ledger))->day($date, false)['closing'];
        (new LedgerActions($ledger))->closeDay($date, $closing, null, $this->owner);
    }

    // ================================================================== large sample (chunked)

    /**
     * About 210 more gold pieces, about 300 ornament products with several thousand pieces, a few ornaments sent to the
     * branch, and ornament / mixed invoices — at --scale percent. Each chunk is its own short transaction.
     */
    private function bulk(int $scale): void
    {
        $n = fn (int $full, int $min) => max($min, intdiv($full * $scale, 100));
        $this->bulkGold($n(self::BULK_GOLD, 4));
        $this->bulkOrnaments($n(self::BULK_ORNAMENTS, 8));
        $this->ornamentsToBranch();
        $this->ornamentSales($n(self::BULK_ORNAMENT_INVOICES, 6));
    }

    private function markComplete(): void
    {
        $settings = $this->shop->fresh()->settings ?? [];
        data_set($settings, 'demo.complete', true);
        $this->shop->forceFill(['settings' => $settings])->save();
    }

    /** Run $fn for 0..$total-1 in transactions of CHUNK, printing progress. */
    private function chunked(string $label, int $total, callable $fn): void
    {
        for ($from = 0; $from < $total; $from += self::CHUNK) {
            $to = min($total, $from + self::CHUNK);
            DB::transaction(function () use ($from, $to, $fn) {
                for ($i = $from; $i < $to; $i++) {
                    $fn($i);
                }
            });
            Account::flushCache();
            $this->line(sprintf('  %s %d/%d', $label, $to, $total));
        }
    }

    /** Milligram integer → "g.mmm" gram string (no float anywhere). */
    private static function grams(int $mg): string
    {
        return intdiv($mg, 1000).'.'.str_pad((string) ($mg % 1000), 3, '0', STR_PAD_LEFT);
    }

    private function bulkGold(int $total): void
    {
        // [category code, Bangla, English, min mg, max mg] — realistic weights for a Bangladeshi shop
        $cats = [
            ['ring', 'আংটি', 'Ring', 2000, 6500], ['necklace', 'হার', 'Necklace', 15000, 45000], ['bangle', 'চুড়ি', 'Bangle', 8000, 25000],
            ['chain', 'চেইন', 'Chain', 4000, 16000], ['earring', 'কানের দুল', 'Earring', 2000, 8000], ['pendant', 'লকেট', 'Pendant', 1500, 5500],
            ['bracelet', 'ব্রেসলেট', 'Bracelet', 6000, 15000], ['nose-pin', 'নাকফুল', 'Nose pin', 300, 1200], ['other', 'ব্রাইডাল সেট', 'Bridal set', 40000, 90000],
        ];
        $designs = [['ফুলেল', 'Floral'], ['রাজকীয়', 'Royal'], ['হালকা', 'Light'], ['নকশি', 'Nakshi'], ['মিনাকারি', 'Meenakari'],
            ['পাথর বসানো', 'Stone-set'], ['অ্যান্টিক', 'Antique'], ['টুইস্ট', 'Twist'], ['বলের', 'Ball'], ['পাতা নকশা', 'Leaf']];
        $purities = ['22K', '22K', '21K', '18K', '22K', '21K'];
        $perGramCost = ['22K' => '9400', '21K' => '8900', '18K' => '7600'];   // SAMPLE cost per gram
        $this->as($this->owner);

        $this->chunked('gold pieces', $total, function (int $i) use ($cats, $designs, $purities, $perGramCost) {
            [$code, $bn, $en, $min, $max] = $cats[$i % count($cats)];
            [$dBn, $dEn] = $designs[intdiv($i, count($cats)) % count($designs)];
            $purity = $purities[$i % count($purities)];
            $gross = self::grams($min + (($i * 7919 + 13) % ($max - $min)));
            $attrs = [
                'category_id' => $this->category($code), 'purity_id' => $this->purity($purity), 'gross_weight' => $gross,
                'name_bn' => "{$dBn} {$bn}", 'name_en' => "{$dEn} {$en}", 'notes' => 'নমুনা তথ্য',
                'cost_price' => Decimal::of($gross)->mul($perGramCost[$purity])->round(0)->toScale(2),
            ];
            $attrs += in_array($code, ['necklace', 'other'], true)
                ? ['making_type' => 'fixed', 'making_value' => (string) (8000 + 1000 * ($i % 5))]
                : ['making_type' => 'per_gram', 'making_value' => (string) (400 + 50 * ($i % 6)), 'wastage_type' => 'percent', 'wastage_value' => (string) (6 + $i % 4)];
            if ($i % 9 === 4 && $code !== 'nose-pin') {
                $attrs['stone_weight'] = '0.200';
                $attrs['stone_charge'] = '2500';
            }
            if ($i % 4 === 3) {
                $attrs['source'] = 'purchase';
                $attrs['paid_with'] = ['cash', 'bank', 'credit'][$i % 3];
                $attrs['supplier_party_id'] = $this->suppliers[$i % 2]->id;
            } else {
                $attrs['source'] = 'opening';
            }
            $this->bulkGold[] = StockService::receive($attrs, $this->owner->id)->id;
        });
    }

    private function bulkOrnaments(int $total): void
    {
        // [Bangla, English, lowest sale price, highest, step] — SAMPLE prices in taka per piece (a pair for churi)
        $cats = [
            ['ব্রাইডাল সেট', 'Bridal set', 3500, 12000, 250], ['চোকার', 'Choker', 800, 2800, 100], ['জড়োয়া হার', 'Jorowa necklace', 1500, 6000, 250],
            ['কুন্দন সেট', 'Kundan set', 2500, 8500, 250], ['মুক্তার মালা', 'Pearl mala', 600, 2600, 100], ['চুড়ি (জোড়া)', 'Churi (pair)', 150, 650, 50],
            ['বালা', 'Bala', 400, 1600, 100], ['ঝুমকা', 'Jhumka', 250, 1250, 50], ['কানের দুল', 'Earrings', 150, 850, 50],
            ['টিকলি', 'Tikli', 200, 900, 50], ['নথ', 'Nath', 150, 750, 50], ['পায়েল', 'Payel', 300, 1300, 50],
            ['আংটি', 'Ring', 100, 500, 50], ['ব্রেসলেট', 'Bracelet', 250, 950, 50], ['টায়রা ও সিঁথি', 'Tiara & sinthi', 500, 2000, 100],
        ];
        $designs = ['গোল্ডেন', 'রূপালি', 'লাল পাথর', 'সবুজ পাথর', 'মুক্তা বসানো', 'মিনাকারি', 'অ্যান্টিক', 'রোজ গোল্ড', 'নীল পাথর', 'সাদা পাথর',
            'কপার', 'ফুলেল', 'রাজকীয়', 'হালকা', 'ভারী', 'মেরুন', 'ময়ূর নকশা', 'চাঁদ নকশা', 'পোলকি', 'কাচের'];
        $this->as($this->owner);

        $this->chunked('ornament products', $total, function (int $i) use ($cats, $designs) {
            [$bn, $en, $min, $max, $step] = $cats[$i % count($cats)];
            $design = $designs[intdiv($i, count($cats)) % count($designs)];
            $steps = intdiv($max - $min, $step) + 1;
            $sale = $min + (($i * 7) % $steps) * $step;
            $cost = intdiv($sale * 58, 100);                              // whole taka, integer arithmetic
            $qty = $i % 13 === 5 ? 2 : 4 + ($i * 7) % 24;                 // 2..27 pieces; every 13th is low
            $p = OrnamentService::createProduct([
                'name_bn' => "{$design} {$bn}", 'name_en' => "{$en} ".($i + 1), 'category' => $bn,
                'sale_price' => (string) $sale, 'cost_price' => (string) $cost, 'low_stock_level' => '5',
            ], $this->owner);
            $receive = ['client_uuid' => $this->uuid(), 'quantity' => (string) $qty, 'unit_cost' => (string) $cost, 'source' => 'opening'];
            if ($i % 5 === 4) {
                $receive = ['source' => 'purchase', 'paid_with' => ['cash', 'bank', 'credit', 'bkash'][$i % 4], 'supplier_party_id' => $this->suppliers[$i % 2]->id] + $receive;
            }
            OrnamentService::receive($p, $receive, $this->owner);
            $this->ornaments[] = $p->id;
        });
    }

    private function ornamentsToBranch(): void
    {
        $this->as($this->owner);
        $sent = 0;
        DB::transaction(function () use (&$sent) {
            foreach ($this->ornaments as $id) {
                if ($sent >= 6) {
                    break;
                }
                if (OrnamentService::quantityAt($id, $this->shop->id) >= 6) {
                    OrnamentService::transfer(\App\Models\OrnamentProduct::findOrFail($id), $this->branch->id, '3', $this->uuid(), $this->owner, 'ডেমো: শাখায় পাঠানো');
                    $sent++;
                }
            }
        });
        $this->line("  ornaments sent to the branch: {$sent} products");
    }

    private function ornamentSales(int $total): void
    {
        $methods = ['cash', 'bkash', 'card', 'nagad', 'bank'];
        $pick = function (int $k, int $shopId): ?array {
            $count = count($this->ornaments);
            for ($t = 0; $t < $count; $t++) {
                $id = $this->ornaments[($k * 11 + $t) % $count];
                $have = OrnamentService::quantityAt($id, $shopId);
                if ($have >= 1) {
                    return ['product_id' => $id, 'quantity' => (string) min($have, 1 + $k % 2)];
                }
            }

            return null;
        };

        $this->chunked('ornament / mixed invoices', $total, function (int $k) use ($methods, $pick, $total) {
            $atBranch = $k === $total - 1;
            $at = $atBranch ? $this->branch : $this->shop;
            $this->as($this->owner, $at);
            $first = $pick($k, $at->id);
            if ($first === null) {
                return;
            }
            $rows = [$first];
            if ($k % 5 === 1 && ($second = $pick($k + 7, $at->id)) && $second['product_id'] !== $first['product_id']) {
                $rows[] = $second;
            }
            if ($k % 6 === 2) {
                $rows[0]['discount'] = '50';
            }
            $input = ['ornaments' => $rows];
            if (! $atBranch && $k % 7 === 3 && $this->bulkGold !== []) {
                $input['items'] = [['item_id' => array_pop($this->bulkGold)]];   // a mixed invoice: gold + ornaments
            }
            $grand = Decimal::of(InvoiceService::quote($input)['totals']['grand_total']);
            $party = $this->customers[$k % count($this->customers)];
            if ($k === 4) {   // on credit: part paid, the rest due from the customer
                $input += ['party_id' => $party->id, 'payments' => [['method' => 'cash', 'amount' => $grand->sub($grand->div(2, 0))->toScale(2)]]];
            } else {
                $input += ['party_id' => $k % 3 === 0 ? null : $party->id, 'payments' => [['method' => $methods[$k % count($methods)], 'amount' => $grand->toScale(2)]]];
            }
            $invoice = InvoiceService::issue($input + ['client_uuid' => $this->uuid(), 'expected_total' => $grand->toScale(2)], $this->owner);
            if ($k === 5) {
                InvoiceService::cancel($invoice->fresh(), 'ডেমো: ভুল অর্নামেন্ট বিল করা হয়েছিল', $this->owner);
            }
        });
        $this->as($this->owner);
    }
}
