<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The chart of accounts, one per BUSINESS (`shop_id` = business root, never a branch).
 *
 *  - Seeded from App\Support\Accounting\ChartOfAccountsTemplate by App\Support\Ledger\ChartOfAccounts::seedFor()
 *    (idempotent); the shop may rename, add or deactivate accounts afterwards.
 *  - `system_key` is how code finds "the cash account" whatever the shop renamed it to (UNIQUE per business;
 *    NULL for accounts the shop added itself — several NULLs are allowed by both MySQL and SQLite).
 *  - Hierarchy is by CODE PREFIX (1xxx assets …). There is deliberately NO self-referencing foreign key, so the
 *    bulk delete of a never-used business's reference rows (Admin\ShopController::destroy) cannot trip one.
 *  - Journal lines reference accounts with RESTRICT: an account that was ever posted to cannot be deleted.
 *    Its code/type/unit cannot change either (model guard in App\Models\Account).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();   // business root
            $table->string('code', 32);
            $table->string('system_key', 64)->nullable();
            $table->string('name_bn');
            $table->string('name_en');
            $table->string('type', 16);          // asset | liability | equity | income | expense
            $table->string('unit', 8);           // money | gold
            $table->string('party_type', 16)->nullable();
            $table->boolean('is_memo')->default(false);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();

            $table->unique(['shop_id', 'code']);
            $table->unique(['shop_id', 'system_key']);
        });

        $driver = Schema::getConnection()->getDriverName();
        $type = "type IN ('asset','liability','equity','income','expense')";
        $unit = "unit IN ('money','gold')";

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE accounts ADD CONSTRAINT accounts_type_check CHECK ({$type})");
            DB::statement("ALTER TABLE accounts ADD CONSTRAINT accounts_unit_check CHECK ({$unit})");
        } elseif ($driver === 'sqlite') {
            // SQLite cannot add a CHECK to an existing table; triggers enforce the same rule on every write
            foreach (['INSERT', 'UPDATE'] as $event) {
                $name = 'accounts_check_'.strtolower($event);
                DB::unprepared("CREATE TRIGGER {$name} BEFORE {$event} ON accounts BEGIN
                    SELECT RAISE(ABORT, 'accounts: type must be asset, liability, equity, income or expense') WHERE NOT (NEW.{$type});
                    SELECT RAISE(ABORT, 'accounts: unit must be money or gold') WHERE NOT (NEW.{$unit});
                END");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('accounts');
    }
};
