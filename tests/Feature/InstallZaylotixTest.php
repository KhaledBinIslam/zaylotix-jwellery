<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * `zaylotix:install` is the only way a platform administrator is created. These
 * tests pin the properties that matter: strong password enforced everywhere,
 * runs once, password never echoed or stored in clear text.
 */
class InstallZaylotixTest extends TestCase
{
    use RefreshDatabase;

    private const PW_ENV = 'ZX_TEST_INSTALL_PASSWORD';

    private const STRONG = 'Tr1ckyGold#Pass';

    protected function tearDown(): void
    {
        putenv(self::PW_ENV); // unset
        parent::tearDown();
    }

    private function install(array $overrides = []): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('zaylotix:install', array_merge([
            '--name' => 'Rahim Uddin',
            '--email' => 'Owner@Example.COM',
            '--password-env' => self::PW_ENV,
            '--force' => true,
            '--no-interaction' => true,
        ], $overrides));
    }

    public function test_a_fresh_system_has_no_administrator_and_no_business_data(): void
    {
        $this->assertSame(0, Admin::count());
        $this->assertSame(0, \App\Models\Shop::withoutGlobalScopes()->count());
        $this->assertSame(0, \App\Models\User::withoutGlobalScopes()->count());
    }

    public function test_bare_db_seed_creates_nothing(): void
    {
        $this->artisan('db:seed')->assertSuccessful();

        $this->assertSame(0, Admin::count());
        $this->assertSame(0, \App\Models\Shop::withoutGlobalScopes()->count());
        $this->assertSame(0, \App\Models\User::withoutGlobalScopes()->count());
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('audit_logs')->count());
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('features')->count(), 'no feature/package rows are seeded either');
    }

    public function test_it_creates_one_super_admin_with_a_hashed_password(): void
    {
        putenv(self::PW_ENV.'='.self::STRONG);

        $this->install()->assertSuccessful();

        $this->assertSame(1, Admin::count());
        $admin = Admin::firstOrFail();
        $this->assertSame('owner@example.com', $admin->email, 'email is normalised to lower-case');
        $this->assertSame('super_admin', $admin->role);
        $this->assertNotSame(self::STRONG, $admin->password);
        $this->assertTrue(Hash::check(self::STRONG, $admin->password));
    }

    public function test_the_password_is_never_printed(): void
    {
        putenv(self::PW_ENV.'='.self::STRONG);

        $this->install()->doesntExpectOutputToContain(self::STRONG)->assertSuccessful();
    }

    public function test_weak_passwords_are_refused_in_every_environment_including_testing(): void
    {
        foreach (['password', 'password1234', 'Zaylotix@2026Rocks', 'short'] as $weak) {
            putenv(self::PW_ENV.'='.$weak);

            $this->install()->assertFailed();
            $this->assertSame(0, Admin::count(), "weak password '{$weak}' must not create an account");
        }
    }

    public function test_password_containing_the_admins_own_name_or_email_is_refused(): void
    {
        putenv(self::PW_ENV.'=Rahim-Uddin#4821');

        $this->install()->assertFailed();
        $this->assertSame(0, Admin::count());
    }

    public function test_it_refuses_to_run_twice(): void
    {
        putenv(self::PW_ENV.'='.self::STRONG);
        $this->install()->assertSuccessful();

        $this->install(['--email' => 'second@example.com'])->assertFailed();

        $this->assertSame(1, Admin::count());
        $this->assertSame('owner@example.com', Admin::firstOrFail()->email);
    }

    public function test_it_requires_a_password_source_when_not_interactive(): void
    {
        $this->artisan('zaylotix:install', [
            '--name' => 'Rahim Uddin', '--email' => 'owner@example.com', '--force' => true, '--no-interaction' => true,
        ])->assertFailed();

        $this->assertSame(0, Admin::count());
    }

    public function test_an_unset_password_variable_is_refused(): void
    {
        $this->install(['--password-env' => 'ZX_TEST_DEFINITELY_NOT_SET'])->assertFailed();

        $this->assertSame(0, Admin::count());
    }

    public function test_invalid_email_is_refused(): void
    {
        putenv(self::PW_ENV.'='.self::STRONG);

        $this->install(['--email' => 'not-an-email'])->assertFailed();

        $this->assertSame(0, Admin::count());
    }
}
