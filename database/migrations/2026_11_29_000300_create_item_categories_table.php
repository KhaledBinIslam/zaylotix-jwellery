<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Jewellery categories (ring, necklace, bangle …).
 *
 * Business-level reference data: `shop_id` holds the BUSINESS ROOT (main shop), exactly like `purities`. The system
 * creates a SMALL standard list when a business is provisioned (App\Support\Inventory\CategoryCatalog); the shop may
 * rename, deactivate or add its own. A category that items point at can never be deleted (RESTRICT) — it is
 * deactivated instead. `metal` is a grouping hint (gold | silver | other); it is not a price or purity rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('item_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();      // business root
            $table->string('code', 32);
            $table->string('name_bn');
            $table->string('name_en');
            $table->string('metal', 8)->default('gold');                                // gold | silver | other
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->unique(['shop_id', 'code']);
        });

        $this->addChecks('item_categories', [
            'item_categories_metal_allowed' => "{P}metal IN ('gold','silver','other')",
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('item_categories');
    }

    /**
     * Database-level CHECKs. MySQL/MariaDB take real CHECK constraints. SQLite cannot add a constraint to an existing
     * table, so the very same predicate guards INSERT and UPDATE as triggers (the tests run on SQLite).
     * `{P}` stands for the column prefix: empty for a CHECK, `NEW.` inside a trigger.
     *
     * @param  array<string,string>  $rules  constraint name => predicate that must hold for every row
     */
    private function addChecks(string $table, array $rules): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            foreach ($rules as $name => $predicate) {
                DB::statement("ALTER TABLE `{$table}` ADD CONSTRAINT `{$name}` CHECK (".str_replace('{P}', '', $predicate).')');
            }
        } elseif ($driver === 'sqlite') {
            $body = '';
            foreach ($rules as $name => $predicate) {
                $body .= "SELECT RAISE(ABORT, '{$name}') WHERE NOT (".str_replace('{P}', 'NEW.', $predicate).");\n";
            }
            DB::unprepared("CREATE TRIGGER {$table}_check_insert BEFORE INSERT ON {$table} BEGIN {$body} END");
            DB::unprepared("CREATE TRIGGER {$table}_check_update BEFORE UPDATE ON {$table} BEGIN {$body} END");
        }
    }
};
