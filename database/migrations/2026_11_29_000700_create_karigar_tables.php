<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Karigar / manufacturing - Module 8. Accounting map and rules: docs/jewellery/08_KARIGAR.md.
 *
 *  work_orders            one job given to a karigar (a party with is_karigar). `shop_id` = the branch, `business_id` = the
 *                         business root. Wage terms and the allowed wastage % are SNAPSHOTTED. Immutable except ONE close
 *                         (open -> completed | cancelled) which also records the computed wastage and the closing journal.
 *  gold_issues            gold handed to the karigar (one purity per row). Append-only.
 *  gold_receipts          what came back: finished pieces (optionally linked to the stock item created for them), scrap,
 *                         or returned gold. Append-only.
 *  karigar_wage_entries   wages earned (accrual) and paid (payment) per order. Append-only.
 * Every child row is written only while its order is open (wage payments also on a completed order); none is ever updated
 * or deleted (triggers, even for raw SQL). Each row carries the journal that posted it.
 */
return new class extends Migration
{
    private const KEEP = ['shop_id', 'business_id', 'number', 'client_uuid', 'party_id', 'description', 'design', 'order_date',
        'expected_return_date', 'wage_type', 'wage_value', 'allowed_wastage_percent', 'notes', 'created_by', 'created_at'];

    public function up(): void
    {
        Schema::create('work_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();
            $table->foreignId('business_id')->constrained('shops')->restrictOnDelete();
            $table->string('number', 40);
            $table->string('client_uuid', 64);
            $table->unsignedBigInteger('party_id');                                         // the karigar; no FK (parties are never hard-deleted once used)
            $table->string('description', 500);
            $table->string('design', 255)->nullable();
            $table->date('order_date');
            $table->date('expected_return_date')->nullable();
            $table->string('wage_type', 12);                                                // per_gram | per_piece | fixed
            $table->decimal('wage_value', 16, 2);
            $table->decimal('allowed_wastage_percent', 7, 4);
            $table->string('notes', 500)->nullable();
            $table->string('status', 12)->default('open');
            $table->decimal('wastage_weight', 16, 5)->nullable();                          // set once at completion
            $table->decimal('wastage_fine', 16, 5)->nullable();
            $table->boolean('wastage_over_limit')->nullable();
            $table->foreignId('close_journal_id')->nullable()->constrained('journals')->restrictOnDelete();
            $table->date('closed_on')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('close_reason', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['business_id', 'number'], 'work_orders_number_unique');
            $table->unique(['business_id', 'client_uuid'], 'work_orders_client_uuid_unique');
            $table->index(['shop_id', 'status']);
            $table->index(['business_id', 'party_id']);
        });

        Schema::create('gold_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained('work_orders')->restrictOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();
            $table->foreignId('business_id')->constrained('shops')->restrictOnDelete();
            $table->unsignedBigInteger('party_id');
            $table->string('client_uuid', 64);
            $table->date('issued_on');
            $table->unsignedBigInteger('purity_id')->nullable();
            $table->string('purity_code', 20);
            $table->decimal('fineness', 12, 10);
            $table->decimal('weight', 16, 5);
            $table->decimal('fine', 16, 5);
            $table->string('note', 255)->nullable();
            $table->foreignId('journal_id')->constrained('journals')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['business_id', 'client_uuid'], 'gold_issues_client_uuid_unique');
            $table->index('work_order_id');
            $table->index(['business_id', 'party_id']);
        });

        Schema::create('gold_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained('work_orders')->restrictOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();
            $table->foreignId('business_id')->constrained('shops')->restrictOnDelete();
            $table->unsignedBigInteger('party_id');
            $table->string('client_uuid', 64);
            $table->unsignedSmallInteger('line_no');
            $table->date('received_on');
            $table->string('kind', 16);                                                     // finished | scrap | returned_gold
            $table->string('description', 255)->nullable();
            $table->unsignedBigInteger('purity_id')->nullable();
            $table->string('purity_code', 20);
            $table->decimal('fineness', 12, 10);
            $table->decimal('gross_weight', 16, 5);
            $table->decimal('stone_weight', 16, 5);
            $table->decimal('weight', 16, 5);                                               // net gold weight
            $table->decimal('fine', 16, 5);
            $table->foreignId('item_id')->nullable()->constrained('items')->restrictOnDelete();
            $table->foreignId('journal_id')->constrained('journals')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['business_id', 'client_uuid', 'line_no'], 'gold_receipts_client_uuid_unique');
            $table->index('work_order_id');
        });

        Schema::create('karigar_wage_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained('work_orders')->restrictOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();
            $table->foreignId('business_id')->constrained('shops')->restrictOnDelete();
            $table->unsignedBigInteger('party_id');
            $table->string('kind', 10);                                                     // accrual | payment
            $table->date('entry_date');
            $table->decimal('amount', 16, 2);
            $table->string('basis', 120)->nullable();                                       // e.g. "49.50000 g x 100.00"
            $table->string('method', 12)->nullable();                                       // payments: cash | bank | bkash | nagad
            $table->string('reference', 120)->nullable();
            $table->string('client_uuid', 64);
            $table->foreignId('journal_id')->constrained('journals')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['business_id', 'client_uuid', 'kind'], 'karigar_wage_entries_client_uuid_unique');
            $table->index('work_order_id');
        });

        $this->guards();
    }

    public function down(): void
    {
        foreach (['karigar_wage_entries', 'gold_receipts', 'gold_issues', 'work_orders'] as $t) {
            Schema::dropIfExists($t);
        }
    }

    private function guards(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $mysql = in_array($driver, ['mysql', 'mariadb'], true);
        if (! $mysql && $driver !== 'sqlite') {
            return;
        }

        $open = fn (string $t) => "EXISTS (SELECT 1 FROM work_orders w WHERE w.id = NEW.work_order_id AND w.status = 'open' AND w.business_id = NEW.business_id AND w.party_id = NEW.party_id)";
        $rules = [
            'work_orders' => [
                'work_orders_status_open' => "NEW.status = 'open'",
                'work_orders_wage_type' => "NEW.wage_type IN ('per_gram','per_piece','fixed')",
                'work_orders_wage_not_negative' => 'NEW.wage_value >= 0',
                'work_orders_wastage_range' => 'NEW.allowed_wastage_percent >= 0 AND NEW.allowed_wastage_percent <= 100',
                'work_orders_branch_in_business' => 'EXISTS (SELECT 1 FROM shops s WHERE s.id = NEW.shop_id AND COALESCE(s.parent_shop_id, s.id) = NEW.business_id)',
            ],
            'gold_issues' => [
                'gold_issues_order_open' => $open('gold_issues'),
                'gold_issues_positive' => 'NEW.weight > 0 AND NEW.fine > 0 AND NEW.fine <= NEW.weight',
            ],
            'gold_receipts' => [
                'gold_receipts_order_open' => $open('gold_receipts'),
                'gold_receipts_kind' => "NEW.kind IN ('finished','scrap','returned_gold')",
                'gold_receipts_positive' => 'NEW.weight > 0 AND NEW.fine > 0 AND NEW.fine <= NEW.weight',
                'gold_receipts_item_only_finished' => "NEW.item_id IS NULL OR NEW.kind = 'finished'",
            ],
            'karigar_wage_entries' => [
                'karigar_wage_entries_kind' => "NEW.kind IN ('accrual','payment')",
                'karigar_wage_entries_positive' => 'NEW.amount > 0',
                'karigar_wage_entries_order' => "EXISTS (SELECT 1 FROM work_orders w WHERE w.id = NEW.work_order_id AND w.business_id = NEW.business_id AND w.party_id = NEW.party_id"
                    ." AND (w.status = 'open' OR (NEW.kind = 'payment' AND w.status = 'completed')))",
            ],
        ];

        foreach ($rules as $table => $set) {
            if ($mysql) {
                $body = '';
                foreach ($set as $name => $pred) {
                    $body .= "IF NOT ({$pred}) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$name}'; END IF;\n";
                }
                DB::unprepared("CREATE TRIGGER {$table}_check_insert BEFORE INSERT ON {$table} FOR EACH ROW BEGIN {$body} END");
                DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} rows cannot be deleted'");
            } else {
                $body = '';
                foreach ($set as $name => $pred) {
                    $body .= "SELECT RAISE(ABORT, '{$name}') WHERE NOT ({$pred});\n";
                }
                DB::unprepared("CREATE TRIGGER {$table}_check_insert BEFORE INSERT ON {$table} BEGIN {$body} END");
                DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, '{$table} rows cannot be deleted'); END");
            }
        }

        foreach (['gold_issues', 'gold_receipts', 'karigar_wage_entries'] as $table) {
            DB::unprepared($mysql
                ? "CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} rows are immutable'"
                : "CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, '{$table} rows are immutable'); END");
        }

        $same = fn (string $c) => $mysql ? "NOT (NEW.{$c} <=> OLD.{$c})" : "NEW.{$c} IS NOT OLD.{$c}";
        $changed = implode(' OR ', array_map($same, self::KEEP));
        // exactly one legal update: close once (open -> completed | cancelled) with the closing user and date
        $close = "(OLD.status = 'open' AND NEW.status IN ('completed','cancelled') AND NEW.closed_on IS NOT NULL AND NEW.closed_by IS NOT NULL"
            ." AND (NEW.status = 'completed' OR (NEW.close_reason IS NOT NULL AND NEW.wastage_fine IS NULL)))";
        $immutable = 'work orders are immutable: only one closing is allowed';

        DB::unprepared($mysql
            ? "CREATE TRIGGER work_orders_guard_update BEFORE UPDATE ON work_orders FOR EACH ROW BEGIN
                   IF {$changed} OR NOT {$close} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$immutable}'; END IF;
               END"
            : "CREATE TRIGGER work_orders_guard_update BEFORE UPDATE ON work_orders BEGIN
                   SELECT RAISE(ABORT, '{$immutable}') WHERE {$changed} OR NOT {$close};
               END");
    }
};
