<?php

namespace App\Console\Commands;

use App\Models\Admin;
use App\Support\Safety\DatabaseGuard;
use App\Support\Safety\DatabaseSafetyException;
use App\Support\Security\PasswordPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/**
 * The ONLY way a platform administrator comes into existence.
 *
 * No seeder creates accounts, shops, or demo data. This command:
 *  1. verifies the target database is an approved Zaylotix Jewellery database;
 *  2. refuses to run twice (an installed system is never silently re-bootstrapped);
 *  3. requires a strong password (PasswordPolicy) in every environment;
 *  4. never prints the password.
 *
 * Unattended installs (CI, provisioning scripts) pass the NAME of an environment
 * variable holding the password via --password-env — never the password itself on
 * the command line, where it would land in shell history and process listings.
 */
class InstallZaylotix extends Command
{
    protected $signature = 'zaylotix:install
        {--name= : Full name of the first platform administrator}
        {--email= : Login email of the first platform administrator}
        {--password-env= : NAME of an environment variable that holds the password (unattended installs)}
        {--force : Skip the interactive confirmation of the target database}';

    protected $description = 'Create the first platform administrator (the only supported way to bootstrap a new Zaylotix Jewellery ERP installation).';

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

        if (! Schema::hasTable('admins')) {
            $this->error('The database has no tables yet. Run `php artisan migrate` first.');

            return self::FAILURE;
        }

        if (Admin::query()->exists()) {
            $this->error('This installation already has an administrator. `zaylotix:install` only bootstraps a brand-new system.');
            $this->line('Additional administrators are created from the Admin console by an existing super admin.');

            return self::FAILURE;
        }

        $database = (string) ($config['database'] ?? '?');
        $this->info("Target database: {$database} ({$connection})");
        if (! $this->option('force') && $this->input->isInteractive() && ! $this->confirm("Create the first administrator in '{$database}'?", true)) {
            $this->warn('Cancelled. Nothing was changed.');

            return self::FAILURE;
        }

        $name = trim((string) ($this->option('name') ?: $this->ask('Administrator full name')));
        $email = mb_strtolower(trim((string) ($this->option('email') ?: $this->ask('Administrator email'))));

        $validator = Validator::make(['name' => $name, 'email' => $email], [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $password = $this->resolvePassword();
        if ($password === null) {
            return self::FAILURE;
        }

        $personal = array_filter([$name, strstr($email, '@', true) ?: $email, ...preg_split('/\s+/', $name) ?: []]);
        $violations = PasswordPolicy::violations($password, $personal);
        if ($violations !== []) {
            $this->error('That password is not strong enough:');
            foreach ($violations as $v) {
                $this->line("  - {$v}");
            }

            return self::FAILURE;
        }

        DB::transaction(function () use ($name, $email, $password) {
            // Re-check inside the transaction so two simultaneous installs cannot both succeed.
            if (Admin::query()->lockForUpdate()->exists()) {
                throw new \RuntimeException('Another administrator was created while installing.');
            }

            Admin::create(['name' => $name, 'email' => $email, 'password' => $password, 'role' => 'super_admin']);
        });

        $this->info("Platform administrator created: {$email}");
        $this->line('Sign in at /admin/login. The password was not stored anywhere except as a hash.');

        return self::SUCCESS;
    }

    private function resolvePassword(): ?string
    {
        if ($envName = (string) $this->option('password-env')) {
            $value = getenv($envName);
            if ($value === false || $value === '') {
                $this->error("Environment variable {$envName} is not set or empty.");

                return null;
            }

            return (string) $value;
        }

        if (! $this->input->isInteractive()) {
            $this->error('No password source: pass --password-env=NAME (non-interactive) or run interactively.');

            return null;
        }

        $first = (string) $this->secret('Password (min '.PasswordPolicy::MIN_LENGTH.' chars, mixed)');
        $second = (string) $this->secret('Repeat password');
        if (! hash_equals($first, $second)) {
            $this->error('The two passwords do not match.');

            return null;
        }

        return $first;
    }
}
