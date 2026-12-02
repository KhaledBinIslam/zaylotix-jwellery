<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Items — one TAGGED piece of jewellery, held by exactly one BRANCH.
 *
 *  - `shop_id` is the holding branch (stock is per branch: TenantScope); `business_id` is the business root and
 *    carries the uniqueness of the tag number and the barcode. A trigger keeps `shop_id` inside `business_id`
 *    for the life of the row, so a transfer can move an item between branches of ONE business and never out of it.
 *  - Weights are GRAMS in DECIMAL(16,5). `net_weight` is stored and must equal gross − stone; `fine_weight` is the
 *    pure-metal weight (net × fineness) SNAPSHOTTED when the item was received or last adjusted — editing a purity's
 *    fineness later never changes stock that already exists.
 *  - Database CHECKs (real CHECK constraints on MySQL/MariaDB, equivalent triggers on SQLite) refuse an inconsistent
 *    row even through raw SQL. An item can never be deleted (it is written off), its tag number never changes, and
 *    its `business_id` never changes.
 *  - `cost_price` is what the shop paid: sensitive, never serialised by the model (see Item::$hidden).
 *  - `supplier_party_id` deliberately has NO foreign key: parties live in another module's table.
 *
 * `item_tag_counters` is the per-business counter the tag numbers come from. It is incremented inside the
 * transaction that creates the item (row lock), so a rolled-back receive hands the same number out again: numbers
 * are unique and gapless.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();          // the holding branch
            $table->foreignId('business_id')->constrained('shops')->restrictOnDelete();      // business root
            $table->string('tag_no', 40);
            $table->string('barcode', 64);                                                   // defaults to the tag number
            $table->foreignId('category_id')->constrained('item_categories')->restrictOnDelete();
            $table->foreignId('purity_id')->constrained('purities')->restrictOnDelete();
            $table->string('name_bn')->nullable();
            $table->string('name_en')->nullable();
            $table->string('design_no', 60)->nullable();

            // grams, exact
            $table->decimal('gross_weight', 16, 5);
            $table->decimal('stone_weight', 16, 5)->default(0);
            $table->decimal('net_weight', 16, 5);
            $table->decimal('fine_weight', 16, 5);                                           // snapshot: net × fineness at the time

            // how this piece is priced (values feed App\Support\Gold\Pricing)
            $table->string('making_type', 20)->default('none');                             // MakingChargeType
            $table->decimal('making_value', 16, 5)->default(0);
            $table->string('wastage_type', 20)->default('none');                            // WastageType
            $table->decimal('wastage_value', 16, 5)->default(0);
            $table->decimal('stone_charge', 16, 2)->default(0);
            $table->decimal('cost_price', 16, 2)->nullable();                               // what the shop paid — sensitive
            $table->unsignedBigInteger('supplier_party_id')->nullable();                    // no FK: another module's table

            $table->string('status', 16)->default('in_stock');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['business_id', 'tag_no']);
            $table->unique(['business_id', 'barcode']);
            $table->index(['shop_id', 'status']);
            $table->index(['shop_id', 'category_id']);
        });

        Schema::create('item_tag_counters', function (Blueprint $table) {
            $table->foreignId('business_id')->primary()->constrained('shops')->restrictOnDelete();
            $table->unsignedBigInteger('last_number')->default(0);
            $table->timestamps();
        });

        $this->addChecks('items', [
            'items_status_allowed' => "{P}status IN ('in_stock','reserved','sold','transferring','written_off')",
            'items_weights_consistent' => '{P}gross_weight > 0 AND {P}stone_weight >= 0 AND {P}stone_weight <= {P}gross_weight'
                .' AND ABS({P}net_weight - ({P}gross_weight - {P}stone_weight)) < 0.000005',
            'items_fine_weight_in_range' => '{P}fine_weight >= 0 AND {P}fine_weight <= {P}net_weight',
            'items_pricing_config_valid' => "{P}making_type IN ('none','per_gram','per_bhori','fixed','percent_of_gold') AND {P}making_value >= 0"
                ." AND {P}wastage_type IN ('none','percent','grams') AND {P}wastage_value >= 0"
                .' AND {P}stone_charge >= 0 AND ({P}cost_price IS NULL OR {P}cost_price >= 0)',
        ]);

        $this->createGuards();
    }

    public function down(): void
    {
        Schema::dropIfExists('item_tag_counters');
        Schema::dropIfExists('items');
    }

    /**
     * Database-level CHECKs. MySQL/MariaDB take real CHECK constraints. SQLite cannot add a constraint to an existing
     * table, so the very same predicate guards INSERT and UPDATE as triggers (the tests run on SQLite). The weight
     * comparison uses a tolerance of half the last stored decimal (0.000005): the columns hold exact multiples of
     * 0.00001, so on MySQL's exact DECIMAL the difference is either 0 or ≥ 0.00001, and on SQLite (which keeps
     * decimals as binary floats) it absorbs the float noise.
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

    /**
     * Business integrity that no application bug may break:
     *  - a new item sits in a shop of ITS business;
     *  - business_id and tag_no never change;
     *  - shop_id may change (a transfer) only to another shop of the SAME business;
     *  - an item is never deleted.
     */
    private function createGuards(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $inBusiness = 'EXISTS (SELECT 1 FROM shops s WHERE s.id = NEW.shop_id AND COALESCE(s.parent_shop_id, s.id) = NEW.business_id)';

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared("CREATE TRIGGER items_business_insert BEFORE INSERT ON items FOR EACH ROW
                BEGIN
                    IF NOT {$inBusiness} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'items: shop_id must be the business itself or one of its branches'; END IF;
                END");
            DB::unprepared("CREATE TRIGGER items_guard_update BEFORE UPDATE ON items FOR EACH ROW
                BEGIN
                    IF NOT (OLD.business_id <=> NEW.business_id) OR NOT (OLD.tag_no <=> NEW.tag_no) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'items: business_id and tag_no can never change'; END IF;
                    IF NOT (OLD.shop_id <=> NEW.shop_id) AND NOT {$inBusiness} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'items: an item can only move between branches of the same business'; END IF;
                END");
            DB::unprepared("CREATE TRIGGER items_no_delete BEFORE DELETE ON items FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'items: an item cannot be deleted - write it off instead'");
        } elseif ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER items_business_insert BEFORE INSERT ON items
                BEGIN SELECT RAISE(ABORT, 'items: shop_id must be the business itself or one of its branches') WHERE NOT {$inBusiness}; END");
            DB::unprepared("CREATE TRIGGER items_guard_update BEFORE UPDATE ON items
                BEGIN
                    SELECT RAISE(ABORT, 'items: business_id and tag_no can never change') WHERE NEW.business_id IS NOT OLD.business_id OR NEW.tag_no IS NOT OLD.tag_no;
                    SELECT RAISE(ABORT, 'items: an item can only move between branches of the same business') WHERE NEW.shop_id IS NOT OLD.shop_id AND NOT {$inBusiness};
                END");
            DB::unprepared("CREATE TRIGGER items_no_delete BEFORE DELETE ON items
                BEGIN SELECT RAISE(ABORT, 'items: an item cannot be deleted - write it off instead'); END");
        }
    }
};
