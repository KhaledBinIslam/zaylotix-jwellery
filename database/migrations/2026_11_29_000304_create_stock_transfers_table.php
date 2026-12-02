<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Branch-to-branch transfers of ONE item, always inside one business.
 *
 * Lifecycle: pending → accepted | rejected | cancelled (one way). While a transfer is pending the item's status is
 * `transferring` and it can be neither sold nor adjusted. Acceptance (by a user acting for the DESTINATION branch)
 * moves the item — `items.shop_id` changes and a transfer_out + transfer_in movement are written in the same
 * transaction. Rejection (destination) and cancellation (origin) put the item back as `in_stock`.
 *
 * The database itself refuses a transfer whose two branches are not branches of `business_id`, whose origin equals
 * its destination, whose request columns are edited, whose decision is changed once made, or that is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('shops')->restrictOnDelete();
            $table->foreignId('from_shop_id')->constrained('shops')->restrictOnDelete();
            $table->foreignId('to_shop_id')->constrained('shops')->restrictOnDelete();
            $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
            $table->string('status', 16)->default('pending');                               // pending | accepted | rejected | cancelled
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('note', 500)->nullable();                                        // the requester's note
            $table->string('decision_note', 500)->nullable();                               // why it was rejected / cancelled
            $table->timestamps();

            $table->index(['to_shop_id', 'status']);
            $table->index(['from_shop_id', 'status']);
            $table->index(['item_id', 'status']);
            $table->index(['business_id', 'status']);
        });

        $this->addChecks('stock_transfers', [
            'stock_transfers_status_allowed' => "{P}status IN ('pending','accepted','rejected','cancelled')",
        ]);

        $this->createGuards();
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_transfers');
    }

    /**
     * Database-level CHECKs. MySQL/MariaDB take real CHECK constraints. SQLite cannot add a constraint to an existing
     * table, so the very same predicate guards INSERT and UPDATE as triggers (the tests run on SQLite). Rules about the
     * branch columns (origin ≠ destination, same business) live in the guard triggers below instead, because MySQL
     * forbids CHECK constraints on columns that carry foreign-key referential actions.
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

    private function createGuards(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $frozen = ['business_id', 'from_shop_id', 'to_shop_id', 'item_id', 'requested_by', 'note', 'created_at'];
        $decision = ['status', 'decided_by', 'decided_at', 'decision_note'];
        $shopInBusiness = fn (string $col) => "EXISTS (SELECT 1 FROM shops s WHERE s.id = NEW.{$col} AND COALESCE(s.parent_shop_id, s.id) = NEW.business_id)";
        $itemInBusiness = 'EXISTS (SELECT 1 FROM items i WHERE i.id = NEW.item_id AND i.business_id = NEW.business_id)';

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $frozenChanged = implode(' OR ', array_map(fn ($c) => "NOT (OLD.`{$c}` <=> NEW.`{$c}`)", $frozen));
            $decisionChanged = implode(' OR ', array_map(fn ($c) => "NOT (OLD.`{$c}` <=> NEW.`{$c}`)", $decision));
            DB::unprepared("CREATE TRIGGER stock_transfers_guard_insert BEFORE INSERT ON stock_transfers FOR EACH ROW
                BEGIN
                    IF NOT {$shopInBusiness('from_shop_id')} OR NOT {$shopInBusiness('to_shop_id')} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_transfers: both branches must belong to the same business'; END IF;
                    IF NEW.from_shop_id = NEW.to_shop_id THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_transfers: origin and destination must differ'; END IF;
                    IF NOT {$itemInBusiness} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_transfers: the item must belong to the same business'; END IF;
                    IF NEW.status <> 'pending' OR NEW.decided_by IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_transfers: a transfer always starts pending'; END IF;
                END");
            DB::unprepared("CREATE TRIGGER stock_transfers_guard_update BEFORE UPDATE ON stock_transfers FOR EACH ROW
                BEGIN
                    IF {$frozenChanged} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_transfers: a transfer request cannot be edited'; END IF;
                    IF OLD.status <> 'pending' AND ({$decisionChanged}) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_transfers: a decided transfer cannot be changed'; END IF;
                    IF NEW.status <> 'pending' AND (NEW.decided_by IS NULL OR NEW.decided_at IS NULL) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_transfers: a decision needs decided_by and decided_at'; END IF;
                END");
            DB::unprepared("CREATE TRIGGER stock_transfers_no_delete BEFORE DELETE ON stock_transfers FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_transfers: rows cannot be deleted'");
        } elseif ($driver === 'sqlite') {
            $frozenChanged = implode(' OR ', array_map(fn ($c) => "OLD.\"{$c}\" IS NOT NEW.\"{$c}\"", $frozen));
            $decisionChanged = implode(' OR ', array_map(fn ($c) => "OLD.\"{$c}\" IS NOT NEW.\"{$c}\"", $decision));
            DB::unprepared("CREATE TRIGGER stock_transfers_guard_insert BEFORE INSERT ON stock_transfers
                BEGIN
                    SELECT RAISE(ABORT, 'stock_transfers: both branches must belong to the same business') WHERE NOT {$shopInBusiness('from_shop_id')} OR NOT {$shopInBusiness('to_shop_id')};
                    SELECT RAISE(ABORT, 'stock_transfers: origin and destination must differ') WHERE NEW.from_shop_id = NEW.to_shop_id;
                    SELECT RAISE(ABORT, 'stock_transfers: the item must belong to the same business') WHERE NOT {$itemInBusiness};
                    SELECT RAISE(ABORT, 'stock_transfers: a transfer always starts pending') WHERE NEW.status <> 'pending' OR NEW.decided_by IS NOT NULL;
                END");
            DB::unprepared("CREATE TRIGGER stock_transfers_guard_update BEFORE UPDATE ON stock_transfers
                BEGIN
                    SELECT RAISE(ABORT, 'stock_transfers: a transfer request cannot be edited') WHERE {$frozenChanged};
                    SELECT RAISE(ABORT, 'stock_transfers: a decided transfer cannot be changed') WHERE OLD.status <> 'pending' AND ({$decisionChanged});
                    SELECT RAISE(ABORT, 'stock_transfers: a decision needs decided_by and decided_at') WHERE NEW.status <> 'pending' AND (NEW.decided_by IS NULL OR NEW.decided_at IS NULL);
                END");
            DB::unprepared("CREATE TRIGGER stock_transfers_no_delete BEFORE DELETE ON stock_transfers
                BEGIN SELECT RAISE(ABORT, 'stock_transfers: rows cannot be deleted'); END");
        }
    }
};
