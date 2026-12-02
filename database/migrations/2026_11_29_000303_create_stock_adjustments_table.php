<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Weight / purity / cost corrections — a maker–checker record.
 *
 * Nobody edits the weight, purity or cost of a stocked item directly. A person with `inventory.adjust` files a
 * REQUEST here (the proposed weights, optionally a proposed purity and/or cost, and a reason); a DIFFERENT person
 * holding `inventory.approve_adjust` approves it, and only then does the item change — through a `stock_movements`
 * row that carries the before/after weights (`movement_id`). A purity that is NULL here means "unchanged", and so
 * does a NULL proposed cost.
 *
 * Like `gold_rates`, the row is APPEND-ONLY: the columns that record the request are frozen from the moment the row
 * exists, the decision can be made once (pending → approved | rejected, one way), and nothing is ever deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('shops')->restrictOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();          // the branch holding the item
            $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();

            // the complete proposed weights in grams (the current ones are copied in when only the purity/cost changes)
            $table->decimal('proposed_gross_weight', 16, 5);
            $table->decimal('proposed_stone_weight', 16, 5);
            $table->foreignId('proposed_purity_id')->nullable()->constrained('purities')->restrictOnDelete();
            $table->decimal('proposed_cost_price', 16, 2)->nullable();                      // sensitive; never copied into the audit log
            $table->text('reason');

            $table->string('status', 16)->default('pending');                               // pending | approved | rejected
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->foreignId('movement_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
            $table->timestamps();

            $table->index(['item_id', 'status']);
            $table->index(['business_id', 'status']);
        });

        $this->addChecks('stock_adjustments', [
            'stock_adjustments_status_allowed' => "{P}status IN ('pending','approved','rejected')",
            'stock_adjustments_weights_valid' => '{P}proposed_gross_weight > 0 AND {P}proposed_stone_weight >= 0 AND {P}proposed_stone_weight < {P}proposed_gross_weight',
            'stock_adjustments_cost_valid' => '({P}proposed_cost_price IS NULL OR {P}proposed_cost_price >= 0)',
            'stock_adjustments_reason_required' => "({P}reason IS NOT NULL AND {P}reason <> '')",
        ]);

        $this->createGuards();
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_adjustments');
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
            // updates are covered by the guard trigger below (it freezes the request columns and one-ways the decision)
        }
    }

    /**
     * A new row is always PENDING and its request columns can never change; the decision (status, decided_by,
     * decided_at, decision_note, movement_id) may be written once, only while pending, and an approval must name
     * the movement it produced. No row is ever deleted.
     */
    private function createGuards(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $frozen = ['business_id', 'shop_id', 'item_id', 'requested_by', 'proposed_gross_weight', 'proposed_stone_weight', 'proposed_purity_id', 'proposed_cost_price', 'reason', 'created_at'];
        $decision = ['status', 'decided_by', 'decided_at', 'decision_note', 'movement_id'];

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $frozenChanged = implode(' OR ', array_map(fn ($c) => "NOT (OLD.`{$c}` <=> NEW.`{$c}`)", $frozen));
            $decisionChanged = implode(' OR ', array_map(fn ($c) => "NOT (OLD.`{$c}` <=> NEW.`{$c}`)", $decision));
            DB::unprepared("CREATE TRIGGER stock_adjustments_guard_insert BEFORE INSERT ON stock_adjustments FOR EACH ROW
                BEGIN
                    IF NEW.status <> 'pending' OR NEW.decided_by IS NOT NULL OR NEW.movement_id IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_adjustments: a request always starts pending'; END IF;
                END");
            DB::unprepared("CREATE TRIGGER stock_adjustments_guard_update BEFORE UPDATE ON stock_adjustments FOR EACH ROW
                BEGIN
                    IF {$frozenChanged} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_adjustments: a request cannot be edited'; END IF;
                    IF OLD.status <> 'pending' AND ({$decisionChanged}) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_adjustments: a decided adjustment cannot be re-decided'; END IF;
                    IF NEW.status <> 'pending' AND (NEW.decided_by IS NULL OR NEW.decided_at IS NULL) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_adjustments: a decision needs decided_by and decided_at'; END IF;
                    IF NEW.status = 'approved' AND NEW.movement_id IS NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_adjustments: an approval must name its stock movement'; END IF;
                    IF NEW.status = 'pending' AND ({$decisionChanged}) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_adjustments: decision fields can only be set by deciding'; END IF;
                END");
            DB::unprepared("CREATE TRIGGER stock_adjustments_no_delete BEFORE DELETE ON stock_adjustments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_adjustments: rows cannot be deleted'");
        } elseif ($driver === 'sqlite') {
            $frozenChanged = implode(' OR ', array_map(fn ($c) => "OLD.\"{$c}\" IS NOT NEW.\"{$c}\"", $frozen));
            $decisionChanged = implode(' OR ', array_map(fn ($c) => "OLD.\"{$c}\" IS NOT NEW.\"{$c}\"", $decision));
            DB::unprepared("CREATE TRIGGER stock_adjustments_guard_insert BEFORE INSERT ON stock_adjustments
                BEGIN
                    SELECT RAISE(ABORT, 'stock_adjustments: a request always starts pending') WHERE NEW.status <> 'pending' OR NEW.decided_by IS NOT NULL OR NEW.movement_id IS NOT NULL;
                END");
            DB::unprepared("CREATE TRIGGER stock_adjustments_guard_update BEFORE UPDATE ON stock_adjustments
                BEGIN
                    SELECT RAISE(ABORT, 'stock_adjustments: a request cannot be edited') WHERE {$frozenChanged};
                    SELECT RAISE(ABORT, 'stock_adjustments: a decided adjustment cannot be re-decided') WHERE OLD.status <> 'pending' AND ({$decisionChanged});
                    SELECT RAISE(ABORT, 'stock_adjustments: a decision needs decided_by and decided_at') WHERE NEW.status <> 'pending' AND (NEW.decided_by IS NULL OR NEW.decided_at IS NULL);
                    SELECT RAISE(ABORT, 'stock_adjustments: an approval must name its stock movement') WHERE NEW.status = 'approved' AND NEW.movement_id IS NULL;
                    SELECT RAISE(ABORT, 'stock_adjustments: decision fields can only be set by deciding') WHERE NEW.status = 'pending' AND ({$decisionChanged});
                END");
            DB::unprepared("CREATE TRIGGER stock_adjustments_no_delete BEFORE DELETE ON stock_adjustments
                BEGIN SELECT RAISE(ABORT, 'stock_adjustments: rows cannot be deleted'); END");
        }
    }
};
