<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The stock ledger: one immutable row for every change to an item's weight, status or branch.
 *
 * APPEND-ONLY, like `gold_rates` and `audit_logs`: BEFORE UPDATE / BEFORE DELETE triggers (MySQL/MariaDB and
 * SQLite) reject any change, including raw SQL. A mistake is corrected by a new movement, never by editing one.
 *
 *  - `shop_id` is the branch whose stock this movement affects (a transfer writes one row for each side);
 *    `business_id` is the business root. A trigger keeps both, and the item, inside one business.
 *  - Weights are before/after SNAPSHOTS in grams (NULL = not applicable; the `before` side of a `received` row).
 *  - `reason` is required for an adjustment and a write-off (CHECK).
 *  - `(item_id, type, reference_type, reference_id)` is unique: the POS module's sale/return of an item for one
 *    invoice is applied once however many times the call is repeated (NULL references never collide).
 *  - `approved_by` is the second person of a maker–checker decision (adjustments); `created_by` is who initiated it.
 *  - `impersonator_admin_id` records a platform admin acting as the user (no FK: admins live in their own table).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();          // the branch whose stock this affects
            $table->foreignId('business_id')->constrained('shops')->restrictOnDelete();
            $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
            $table->string('type', 24);

            $table->decimal('gross_before', 16, 5)->nullable();
            $table->decimal('gross_after', 16, 5)->nullable();
            $table->decimal('net_before', 16, 5)->nullable();
            $table->decimal('net_after', 16, 5)->nullable();
            $table->decimal('fine_before', 16, 5)->nullable();
            $table->decimal('fine_after', 16, 5)->nullable();
            $table->string('status_before', 16)->nullable();
            $table->string('status_after', 16)->nullable();

            $table->text('reason')->nullable();
            $table->string('reference_type', 40)->nullable();                                // e.g. invoice, stock_adjustment, stock_transfer
            $table->string('reference_id', 40)->nullable();
            $table->foreignId('counterpart_shop_id')->nullable()->constrained('shops')->restrictOnDelete();

            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('impersonator_admin_id')->nullable();
            $table->timestamp('created_at')->useCurrent();                                   // no updated_at: rows never change

            $table->index(['item_id', 'id']);
            $table->index(['shop_id', 'created_at']);
            $table->index(['business_id', 'type']);
            $table->unique(['item_id', 'type', 'reference_type', 'reference_id'], 'stock_movements_once_per_reference');
        });

        $statuses = "'in_stock','reserved','sold','transferring','written_off'";
        $this->addChecks('stock_movements', [
            'stock_movements_type_allowed' => "{P}type IN ('received','adjustment','transfer_out','transfer_in','sold','returned','reserved','released','written_off')",
            'stock_movements_status_allowed' => "({P}status_before IS NULL OR {P}status_before IN ({$statuses})) AND ({P}status_after IS NULL OR {P}status_after IN ({$statuses}))",
            'stock_movements_reason_required' => "{P}type NOT IN ('adjustment','written_off') OR ({P}reason IS NOT NULL AND {P}reason <> '')",
        ]);

        $this->createGuards();
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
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
            // no UPDATE trigger needed: the append-only trigger below refuses every update
        }
    }

    private function createGuards(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $shopInBusiness = fn (string $col) => "EXISTS (SELECT 1 FROM shops s WHERE s.id = NEW.{$col} AND COALESCE(s.parent_shop_id, s.id) = NEW.business_id)";
        $itemInBusiness = 'EXISTS (SELECT 1 FROM items i WHERE i.id = NEW.item_id AND i.business_id = NEW.business_id)';
        $msg = 'stock_movements is append-only: rows cannot be changed or deleted';

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared("CREATE TRIGGER stock_movements_guard_insert BEFORE INSERT ON stock_movements FOR EACH ROW
                BEGIN
                    IF NOT {$shopInBusiness('shop_id')} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_movements: shop_id must belong to business_id'; END IF;
                    IF NEW.counterpart_shop_id IS NOT NULL AND NOT {$shopInBusiness('counterpart_shop_id')} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_movements: counterpart_shop_id must belong to business_id'; END IF;
                    IF NOT {$itemInBusiness} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_movements: the item must belong to business_id'; END IF;
                END");
            DB::unprepared("CREATE TRIGGER stock_movements_no_update BEFORE UPDATE ON stock_movements FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$msg}'");
            DB::unprepared("CREATE TRIGGER stock_movements_no_delete BEFORE DELETE ON stock_movements FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$msg}'");
        } elseif ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER stock_movements_guard_insert BEFORE INSERT ON stock_movements
                BEGIN
                    SELECT RAISE(ABORT, 'stock_movements: shop_id must belong to business_id') WHERE NOT {$shopInBusiness('shop_id')};
                    SELECT RAISE(ABORT, 'stock_movements: counterpart_shop_id must belong to business_id') WHERE NEW.counterpart_shop_id IS NOT NULL AND NOT {$shopInBusiness('counterpart_shop_id')};
                    SELECT RAISE(ABORT, 'stock_movements: the item must belong to business_id') WHERE NOT {$itemInBusiness};
                END");
            DB::unprepared("CREATE TRIGGER stock_movements_no_update BEFORE UPDATE ON stock_movements BEGIN SELECT RAISE(ABORT, '{$msg}'); END");
            DB::unprepared("CREATE TRIGGER stock_movements_no_delete BEFORE DELETE ON stock_movements BEGIN SELECT RAISE(ABORT, '{$msg}'); END");
        }
    }
};
