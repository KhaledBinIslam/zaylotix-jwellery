<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sales invoices (Module 4 — jewellery POS).
 *
 *  - `shop_id` is the ISSUING BRANCH; `business_id` the business root. Numbers are unique per business.
 *  - `client_uuid` (unique per business) makes a submit idempotent: the same uuid returns the stored invoice.
 *  - Everything about the sale is a SNAPSHOT (lines copy tag, name, weights, rate, making/wastage and the full price
 *    breakdown), so a printed invoice never changes when the item, the rate or the settings change later.
 *  - IMMUTABLE: an invoice can never be deleted, and its only permitted change is the one-way cancellation
 *    (status posted → cancelled with cancel_journal_id / cancelled_at / cancelled_by / cancel_reason set once).
 *    Lines and payments can never be changed or deleted. Enforced by triggers (MySQL/MariaDB and SQLite) even for raw SQL.
 *  - CHECKs: grand_total = paid_total + due_total, due_total >= 0, paid_total >= 0; payment amount > 0.
 */
return new class extends Migration
{
    private const KEEP = ['shop_id', 'business_id', 'number', 'client_uuid', 'issue_date', 'party_id', 'subtotal', 'discount_total',
        'tax_total', 'round_off', 'grand_total', 'paid_total', 'due_total', 'created_by', 'created_at'];

    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();          // issuing branch
            $table->foreignId('business_id')->constrained('shops')->restrictOnDelete();      // business root
            $table->string('number', 40);
            $table->string('client_uuid', 64);
            $table->date('issue_date');
            $table->unsignedBigInteger('party_id')->nullable();                             // no FK: parties are never hard-deleted once used
            $table->string('status', 12)->default('posted');
            $table->decimal('subtotal', 16, 2);
            $table->decimal('discount_total', 16, 2);
            $table->decimal('tax_total', 16, 2);
            $table->decimal('round_off', 16, 2);
            $table->decimal('grand_total', 16, 2);
            $table->decimal('paid_total', 16, 2);
            $table->decimal('due_total', 16, 2);
            $table->foreignId('journal_id')->nullable()->constrained('journals')->restrictOnDelete(); // attached once, in the issuing transaction
            $table->foreignId('cancel_journal_id')->nullable()->constrained('journals')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancel_reason', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['business_id', 'number'], 'invoices_number_unique');
            $table->unique(['business_id', 'client_uuid'], 'invoices_client_uuid_unique');
            $table->index(['shop_id', 'issue_date']);
            $table->index(['business_id', 'party_id']);
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('invoices')->restrictOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();           // the invoice's issuing branch (CHECK below)
            $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
            $table->string('tag_no', 40);
            $table->string('name', 255)->nullable();
            $table->string('category', 60)->nullable();
            $table->string('purity_code', 20);
            $table->decimal('fineness', 12, 10);
            $table->decimal('gross_weight', 16, 5);
            $table->decimal('stone_weight', 16, 5);
            $table->decimal('net_weight', 16, 5);
            $table->decimal('fine_weight', 16, 5);
            $table->decimal('rate_per_bhori', 16, 2);
            $table->unsignedBigInteger('rate_id')->nullable();                              // gold_rates id when rate_source = book
            $table->string('rate_source', 10);
            $table->string('making_type', 20);
            $table->decimal('making_value', 16, 5)->nullable();
            $table->string('wastage_type', 20);
            $table->decimal('wastage_value', 16, 5)->nullable();
            $table->decimal('gold_value', 16, 2);
            $table->decimal('wastage_value_amount', 16, 2);
            $table->decimal('making_charge', 16, 2);
            $table->decimal('stone_charge', 16, 2);
            $table->decimal('line_discount', 16, 2);
            $table->decimal('taxable', 16, 2);
            $table->decimal('tax', 16, 2);
            $table->decimal('line_total', 16, 2);
            $table->decimal('cost_price', 16, 2)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('invoice_id');
            $table->index('item_id');
        });

        Schema::create('invoice_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('invoices')->restrictOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();           // the invoice's issuing branch (CHECK below)
            $table->string('method', 12);
            $table->decimal('amount', 16, 2);
            $table->string('reference', 120)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('invoice_id');
        });

        $this->guards();
    }

    public function down(): void
    {
        foreach (['invoice_payments', 'invoice_lines', 'invoices'] as $t) {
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

        // money compared in whole paisa so SQLite's numeric affinity can never produce a float mismatch
        $p = fn (string $c) => $mysql ? "NEW.{$c}" : "CAST(ROUND(NEW.{$c} * 100) AS INTEGER)";
        $invoiceRules = [
            'invoices_totals_balance' => "{$p('grand_total')} = {$p('paid_total')} + {$p('due_total')}",
            'invoices_due_not_negative' => 'NEW.due_total >= 0',
            'invoices_paid_not_negative' => 'NEW.paid_total >= 0',
            'invoices_status_allowed' => "NEW.status IN ('posted','cancelled')",
            'invoices_branch_in_business' => 'EXISTS (SELECT 1 FROM shops s WHERE s.id = NEW.shop_id AND COALESCE(s.parent_shop_id, s.id) = NEW.business_id)',
        ];
        $lineRules = [
            'invoice_lines_rate_source' => "NEW.rate_source IN ('book','manual')",
            'invoice_lines_fine_positive' => 'NEW.fine_weight > 0',
            'invoice_lines_same_branch' => 'EXISTS (SELECT 1 FROM invoices i WHERE i.id = NEW.invoice_id AND i.shop_id = NEW.shop_id)',
        ];
        $paymentRules = [
            'invoice_payments_same_branch' => 'EXISTS (SELECT 1 FROM invoices i WHERE i.id = NEW.invoice_id AND i.shop_id = NEW.shop_id)',
            'invoice_payments_amount_positive' => 'NEW.amount > 0',
            'invoice_payments_method' => "NEW.method IN ('cash','bank','card','cheque','bkash','nagad','advance')",
        ];

        $same = fn (string $c) => $mysql ? "NOT (NEW.{$c} <=> OLD.{$c})" : "NEW.{$c} IS NOT OLD.{$c}";
        $changed = implode(' OR ', array_map($same, self::KEEP));
        // exactly two legal updates:
        //  attach — inside the issuing transaction the journal id is set once (NULL → id), nothing else changes;
        //  cancel — posted → cancelled once, journal unchanged, every cancel column filled.
        $cancelUntouched = "NEW.status = OLD.status AND NEW.cancel_journal_id IS NULL AND NEW.cancelled_at IS NULL AND NEW.cancelled_by IS NULL AND NEW.cancel_reason IS NULL";
        $attach = "(OLD.journal_id IS NULL AND NEW.journal_id IS NOT NULL AND OLD.status = 'posted' AND {$cancelUntouched})";
        $cancel = "(OLD.journal_id IS NOT NULL AND NEW.journal_id = OLD.journal_id AND OLD.status = 'posted' AND NEW.status = 'cancelled'"
            ." AND NEW.cancel_journal_id IS NOT NULL AND NEW.cancelled_at IS NOT NULL AND NEW.cancelled_by IS NOT NULL"
            ." AND NEW.cancel_reason IS NOT NULL AND NEW.cancel_reason <> '')";
        $badCancel = "NOT ({$attach} OR {$cancel})";
        $immutable = 'invoices are immutable: only a one-time cancellation is allowed';

        foreach (['invoices' => $invoiceRules, 'invoice_lines' => $lineRules, 'invoice_payments' => $paymentRules] as $table => $rules) {
            if ($mysql) {
                $body = '';
                foreach ($rules as $name => $pred) {
                    $body .= "IF NOT ({$pred}) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$name}'; END IF;\n";
                }
                DB::unprepared("CREATE TRIGGER {$table}_check_insert BEFORE INSERT ON {$table} FOR EACH ROW BEGIN {$body} END");
                DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} rows cannot be deleted'");
            } else {
                $body = '';
                foreach ($rules as $name => $pred) {
                    $body .= "SELECT RAISE(ABORT, '{$name}') WHERE NOT ({$pred});\n";
                }
                DB::unprepared("CREATE TRIGGER {$table}_check_insert BEFORE INSERT ON {$table} BEGIN {$body} END");
                DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, '{$table} rows cannot be deleted'); END");
            }
        }

        foreach (['invoice_lines', 'invoice_payments'] as $table) {
            DB::unprepared($mysql
                ? "CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} rows are immutable'"
                : "CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, '{$table} rows are immutable'); END");
        }

        DB::unprepared($mysql
            ? "CREATE TRIGGER invoices_guard_update BEFORE UPDATE ON invoices FOR EACH ROW BEGIN
                   IF {$changed} OR {$badCancel} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$immutable}'; END IF;
               END"
            : "CREATE TRIGGER invoices_guard_update BEFORE UPDATE ON invoices BEGIN
                   SELECT RAISE(ABORT, '{$immutable}') WHERE {$changed} OR {$badCancel};
               END");
    }
};
