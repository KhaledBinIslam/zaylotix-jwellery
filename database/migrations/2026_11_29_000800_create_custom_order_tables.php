<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Custom orders - Module 11. Accounting map and rules: docs/jewellery/11_CUSTOM_ORDERS.md.
 *
 *  custom_orders           one piece a customer orders (design, desired purity, approximate weight range, a SNAPSHOT of the
 *                          server's gold-value estimate at the rate of the day, promised delivery date, photos on the private
 *                          disk). `shop_id` = the branch, `business_id` = the business root. Immutable except the one-way
 *                          status transitions open -> ready -> delivered and open -> cancelled (triggers, even for raw SQL).
 *  custom_order_payments   advance receipts (kind = advance) and the one refund at cancellation (kind = refund). Append-only;
 *                          each row carries the journal that posted it.
 */
return new class extends Migration
{
    private const KEEP = ['shop_id', 'business_id', 'number', 'client_uuid', 'party_id', 'description', 'design_notes', 'order_date',
        'promised_date', 'purity_id', 'purity_code', 'weight_min', 'weight_max', 'rate_id', 'rate_per_bhori', 'estimate_min', 'estimate_max',
        'photos', 'work_order_id', 'created_by', 'created_at'];

    public function up(): void
    {
        Schema::create('custom_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();
            $table->foreignId('business_id')->constrained('shops')->restrictOnDelete();
            $table->string('number', 40);
            $table->string('client_uuid', 64);
            $table->unsignedBigInteger('party_id');                                          // the customer; no FK (parties are never hard-deleted once used)
            $table->string('description', 500);
            $table->string('design_notes', 1000)->nullable();
            $table->date('order_date');
            $table->date('promised_date')->nullable();
            $table->unsignedBigInteger('purity_id')->nullable();                             // desired purity (optional)
            $table->string('purity_code', 20)->nullable();
            $table->decimal('weight_min', 16, 5)->nullable();                                // approximate weight range, grams
            $table->decimal('weight_max', 16, 5)->nullable();
            $table->unsignedBigInteger('rate_id')->nullable();                               // estimate snapshot (gold value only)
            $table->decimal('rate_per_bhori', 16, 2)->nullable();
            $table->decimal('estimate_min', 16, 2)->nullable();
            $table->decimal('estimate_max', 16, 2)->nullable();
            $table->json('photos')->nullable();                                              // private-disk paths
            $table->foreignId('work_order_id')->nullable()->constrained('work_orders')->restrictOnDelete();
            $table->string('status', 12)->default('open');
            $table->date('ready_on')->nullable();
            $table->foreignId('ready_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->restrictOnDelete();
            $table->decimal('advance_applied', 16, 2)->nullable();
            $table->date('delivered_on')->nullable();
            $table->foreignId('delivered_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('cancel_journal_id')->nullable()->constrained('journals')->restrictOnDelete();
            $table->date('closed_on')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('close_reason', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['business_id', 'number'], 'custom_orders_number_unique');
            $table->unique(['business_id', 'client_uuid'], 'custom_orders_client_uuid_unique');
            $table->unique('invoice_id', 'custom_orders_invoice_unique');
            $table->index(['shop_id', 'status']);
            $table->index(['business_id', 'party_id']);
        });

        Schema::create('custom_order_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('custom_order_id')->constrained('custom_orders')->restrictOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();
            $table->foreignId('business_id')->constrained('shops')->restrictOnDelete();
            $table->unsignedBigInteger('party_id');
            $table->string('kind', 10);                                                      // advance | refund
            $table->date('paid_on');
            $table->string('method', 12);                                                    // cash | bank | bkash | nagad
            $table->decimal('amount', 16, 2);
            $table->string('reference', 120)->nullable();
            $table->string('client_uuid', 64);
            $table->foreignId('journal_id')->constrained('journals')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['business_id', 'client_uuid', 'kind'], 'custom_order_payments_client_uuid_unique');
            $table->index('custom_order_id');
        });

        $this->guards();
    }

    public function down(): void
    {
        Schema::dropIfExists('custom_order_payments');
        Schema::dropIfExists('custom_orders');
    }

    private function guards(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $mysql = in_array($driver, ['mysql', 'mariadb'], true);
        if (! $mysql && $driver !== 'sqlite') {
            return;
        }

        $rules = [
            'custom_orders' => [
                'custom_orders_status_open' => "NEW.status = 'open'",
                'custom_orders_weight_range' => '(NEW.weight_min IS NULL OR NEW.weight_min > 0) AND (NEW.weight_max IS NULL OR NEW.weight_max > 0)'
                    .' AND (NEW.weight_min IS NULL OR NEW.weight_max IS NULL OR NEW.weight_min <= NEW.weight_max)',
                'custom_orders_branch_in_business' => 'EXISTS (SELECT 1 FROM shops s WHERE s.id = NEW.shop_id AND COALESCE(s.parent_shop_id, s.id) = NEW.business_id)',
                'custom_orders_work_order_business' => 'NEW.work_order_id IS NULL OR EXISTS (SELECT 1 FROM work_orders w WHERE w.id = NEW.work_order_id AND w.business_id = NEW.business_id)',
            ],
            'custom_order_payments' => [
                'custom_order_payments_kind' => "NEW.kind IN ('advance','refund')",
                'custom_order_payments_method' => "NEW.method IN ('cash','bank','bkash','nagad')",
                'custom_order_payments_positive' => 'NEW.amount > 0',
                'custom_order_payments_order' => 'EXISTS (SELECT 1 FROM custom_orders o WHERE o.id = NEW.custom_order_id AND o.business_id = NEW.business_id AND o.party_id = NEW.party_id'
                    ." AND ((NEW.kind = 'advance' AND o.status IN ('open','ready')) OR (NEW.kind = 'refund' AND o.status = 'open')))",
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

        DB::unprepared($mysql
            ? "CREATE TRIGGER custom_order_payments_no_update BEFORE UPDATE ON custom_order_payments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'custom_order_payments rows are immutable'"
            : "CREATE TRIGGER custom_order_payments_no_update BEFORE UPDATE ON custom_order_payments BEGIN SELECT RAISE(ABORT, 'custom_order_payments rows are immutable'); END");

        $same = fn (string $c) => $mysql ? "NOT (NEW.{$c} <=> OLD.{$c})" : "NEW.{$c} IS NOT OLD.{$c}";
        $keep = fn (array $cols) => implode(' OR ', array_map($same, $cols));
        $changed = $keep(self::KEEP);
        // one-way transitions only; each sets exactly its own columns and leaves the others as they were
        $ready = "(OLD.status = 'open' AND NEW.status = 'ready' AND NEW.ready_on IS NOT NULL AND NEW.ready_by IS NOT NULL AND NOT ("
            .$keep(['invoice_id', 'advance_applied', 'delivered_on', 'delivered_by', 'cancel_journal_id', 'closed_on', 'closed_by', 'close_reason']).'))';
        $delivered = "(OLD.status = 'ready' AND NEW.status = 'delivered' AND NEW.invoice_id IS NOT NULL AND NEW.advance_applied IS NOT NULL"
            .' AND NEW.delivered_on IS NOT NULL AND NEW.delivered_by IS NOT NULL AND NOT ('
            .$keep(['ready_on', 'ready_by', 'cancel_journal_id', 'closed_on', 'closed_by', 'close_reason']).'))';
        $cancelled = "(OLD.status = 'open' AND NEW.status = 'cancelled' AND NEW.closed_on IS NOT NULL AND NEW.closed_by IS NOT NULL AND NEW.close_reason IS NOT NULL"
            .' AND NOT ('.$keep(['ready_on', 'ready_by', 'invoice_id', 'advance_applied', 'delivered_on', 'delivered_by']).'))';
        $immutable = 'custom orders are immutable: only one-way status transitions are allowed';

        DB::unprepared($mysql
            ? "CREATE TRIGGER custom_orders_guard_update BEFORE UPDATE ON custom_orders FOR EACH ROW BEGIN
                   IF {$changed} OR NOT ({$ready} OR {$delivered} OR {$cancelled}) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$immutable}'; END IF;
               END"
            : "CREATE TRIGGER custom_orders_guard_update BEFORE UPDATE ON custom_orders BEGIN
                   SELECT RAISE(ABORT, '{$immutable}') WHERE {$changed} OR NOT ({$ready} OR {$delivered} OR {$cancelled});
               END");
    }
};
