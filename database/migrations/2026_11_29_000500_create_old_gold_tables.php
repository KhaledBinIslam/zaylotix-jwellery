<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Old gold (Module 5): gold bought back from a customer for money (type = purchase) or taken as part-payment on a
 * sale (type = exchange, linked to the invoice whose journal carries it).
 *
 *  - `shop_id` is the ISSUING BRANCH; `business_id` the business root. Numbers and client_uuid are unique per business.
 *  - Lines are a SNAPSHOT: weights, purity code + fineness, rate per bhori (+ rate id), deduction (khad) percent and
 *    the full valuation, so a printed voucher never changes when the rate or the settings change later.
 *  - Payments (purchase only) record how the shop paid the customer.
 *  - IMMUTABLE (triggers on MySQL/MariaDB and SQLite, also for raw SQL): never deleted; lines and payments never
 *    updated; a transaction accepts exactly two updates — attaching its journal once (NULL → id) and the one-time
 *    cancellation (posted → cancelled with every cancel column set).
 *  - CHECKs: total_value = gross_value − deduction_total, paid_total ≤ total_value, purchase ⇔ no invoice,
 *    exchange ⇔ invoice; line value = gross value − deduction; fine > 0; deduction percent in [0, 100).
 */
return new class extends Migration
{
    private const KEEP = ['shop_id', 'business_id', 'number', 'client_uuid', 'type', 'party_id', 'txn_date', 'gross_value',
        'deduction_total', 'total_value', 'paid_total', 'invoice_id', 'note', 'created_by', 'created_at'];

    public function up(): void
    {
        Schema::create('old_gold_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();          // issuing branch
            $table->foreignId('business_id')->constrained('shops')->restrictOnDelete();      // business root
            $table->string('number', 40);
            $table->string('client_uuid', 64);
            $table->string('type', 12);                                                     // purchase | exchange
            $table->unsignedBigInteger('party_id');                                          // the customer (no FK: parties are never hard-deleted once used)
            $table->date('txn_date');
            $table->string('status', 12)->default('posted');
            $table->decimal('gross_value', 16, 2);
            $table->decimal('deduction_total', 16, 2);
            $table->decimal('total_value', 16, 2);
            $table->decimal('paid_total', 16, 2);
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->restrictOnDelete();
            $table->string('note', 500)->nullable();
            $table->foreignId('journal_id')->nullable()->constrained('journals')->restrictOnDelete();
            $table->foreignId('cancel_journal_id')->nullable()->constrained('journals')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancel_reason', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['business_id', 'number'], 'old_gold_number_unique');
            $table->unique(['business_id', 'client_uuid'], 'old_gold_client_uuid_unique');
            $table->unique('invoice_id', 'old_gold_invoice_unique');
            $table->index(['shop_id', 'txn_date']);
            $table->index(['business_id', 'party_id']);
        });

        Schema::create('old_gold_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('old_gold_transaction_id')->constrained('old_gold_transactions')->restrictOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();
            $table->unsignedBigInteger('purity_id');
            $table->string('purity_code', 20);
            $table->decimal('fineness', 12, 10);
            $table->string('description', 255)->nullable();
            $table->decimal('gross_weight', 16, 5);
            $table->decimal('stone_weight', 16, 5);
            $table->decimal('net_weight', 16, 5);
            $table->decimal('fine_weight', 16, 5);
            $table->decimal('rate_per_bhori', 16, 2);
            $table->unsignedBigInteger('rate_id');
            $table->decimal('deduction_percent', 7, 4);
            $table->string('deduction_source', 10);                                         // shop | manual
            $table->decimal('gross_value', 16, 2);
            $table->decimal('deduction_amount', 16, 2);
            $table->decimal('value', 16, 2);
            $table->timestamp('created_at')->useCurrent();

            $table->index('old_gold_transaction_id');
        });

        Schema::create('old_gold_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('old_gold_transaction_id')->constrained('old_gold_transactions')->restrictOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();
            $table->string('method', 12);
            $table->decimal('amount', 16, 2);
            $table->string('reference', 120)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('old_gold_transaction_id');
        });

        $this->guards();
    }

    public function down(): void
    {
        foreach (['old_gold_payments', 'old_gold_lines', 'old_gold_transactions'] as $t) {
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

        $p = fn (string $c) => $mysql ? "NEW.{$c}" : "CAST(ROUND(NEW.{$c} * 100) AS INTEGER)";
        $txRules = [
            'old_gold_totals_balance' => "{$p('total_value')} = {$p('gross_value')} - {$p('deduction_total')}",
            'old_gold_total_positive' => 'NEW.total_value > 0',
            'old_gold_paid_range' => "NEW.paid_total >= 0 AND {$p('paid_total')} <= {$p('total_value')}",
            'old_gold_type_allowed' => "(NEW.type = 'purchase' AND NEW.invoice_id IS NULL) OR (NEW.type = 'exchange' AND NEW.invoice_id IS NOT NULL)",
            'old_gold_status_allowed' => "NEW.status = 'posted'",
            'old_gold_branch_in_business' => 'EXISTS (SELECT 1 FROM shops s WHERE s.id = NEW.shop_id AND COALESCE(s.parent_shop_id, s.id) = NEW.business_id)',
            'old_gold_invoice_same_branch' => 'NEW.invoice_id IS NULL OR EXISTS (SELECT 1 FROM invoices i WHERE i.id = NEW.invoice_id AND i.shop_id = NEW.shop_id AND i.party_id = NEW.party_id)',
        ];
        $lineRules = [
            'old_gold_lines_fine_positive' => 'NEW.fine_weight > 0',
            'old_gold_lines_value' => "{$p('value')} = {$p('gross_value')} - {$p('deduction_amount')} AND NEW.value > 0",
            'old_gold_lines_deduction_range' => 'NEW.deduction_percent >= 0 AND NEW.deduction_percent < 100',
            'old_gold_lines_deduction_source' => "NEW.deduction_source IN ('shop','manual')",
            'old_gold_lines_same_branch' => 'EXISTS (SELECT 1 FROM old_gold_transactions t WHERE t.id = NEW.old_gold_transaction_id AND t.shop_id = NEW.shop_id)',
        ];
        $paymentRules = [
            'old_gold_payments_same_branch' => "EXISTS (SELECT 1 FROM old_gold_transactions t WHERE t.id = NEW.old_gold_transaction_id AND t.shop_id = NEW.shop_id AND t.type = 'purchase')",
            'old_gold_payments_amount_positive' => 'NEW.amount > 0',
            'old_gold_payments_method' => "NEW.method IN ('cash','bank','cheque','bkash','nagad')",
        ];

        $same = fn (string $c) => $mysql ? "NOT (NEW.{$c} <=> OLD.{$c})" : "NEW.{$c} IS NOT OLD.{$c}";
        $changed = implode(' OR ', array_map($same, self::KEEP));
        $cancelUntouched = 'NEW.status = OLD.status AND NEW.cancel_journal_id IS NULL AND NEW.cancelled_at IS NULL AND NEW.cancelled_by IS NULL AND NEW.cancel_reason IS NULL';
        $attach = "(OLD.journal_id IS NULL AND NEW.journal_id IS NOT NULL AND OLD.status = 'posted' AND {$cancelUntouched})";
        $cancel = "(OLD.journal_id IS NOT NULL AND NEW.journal_id = OLD.journal_id AND OLD.status = 'posted' AND NEW.status = 'cancelled'"
            .' AND NEW.cancel_journal_id IS NOT NULL AND NEW.cancelled_at IS NOT NULL AND NEW.cancelled_by IS NOT NULL'
            ." AND NEW.cancel_reason IS NOT NULL AND NEW.cancel_reason <> '')";
        $bad = "NOT ({$attach} OR {$cancel})";
        $immutable = 'old gold transactions are immutable: only a one-time cancellation is allowed';

        $tables = ['old_gold_transactions' => $txRules, 'old_gold_lines' => $lineRules, 'old_gold_payments' => $paymentRules];
        foreach ($tables as $table => $rules) {
            $body = '';
            foreach ($rules as $name => $pred) {
                $body .= $mysql
                    ? "IF NOT ({$pred}) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$name}'; END IF;\n"
                    : "SELECT RAISE(ABORT, '{$name}') WHERE NOT ({$pred});\n";
            }
            if ($mysql) {
                DB::unprepared("CREATE TRIGGER {$table}_check_insert BEFORE INSERT ON {$table} FOR EACH ROW BEGIN {$body} END");
                DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} rows cannot be deleted'");
            } else {
                DB::unprepared("CREATE TRIGGER {$table}_check_insert BEFORE INSERT ON {$table} BEGIN {$body} END");
                DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, '{$table} rows cannot be deleted'); END");
            }
        }

        foreach (['old_gold_lines', 'old_gold_payments'] as $table) {
            DB::unprepared($mysql
                ? "CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} rows are immutable'"
                : "CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, '{$table} rows are immutable'); END");
        }

        DB::unprepared($mysql
            ? "CREATE TRIGGER old_gold_transactions_guard_update BEFORE UPDATE ON old_gold_transactions FOR EACH ROW BEGIN
                   IF {$changed} OR {$bad} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$immutable}'; END IF;
               END"
            : "CREATE TRIGGER old_gold_transactions_guard_update BEFORE UPDATE ON old_gold_transactions BEGIN
                   SELECT RAISE(ABORT, '{$immutable}') WHERE {$changed} OR {$bad};
               END");
    }
};
