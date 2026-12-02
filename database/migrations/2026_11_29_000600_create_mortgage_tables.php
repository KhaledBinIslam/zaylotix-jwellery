<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gold mortgage ("bondhok") - Module 7. Accounting map and rules: docs/jewellery/07_MORTGAGE.md.
 *
 *  mortgages        one loan. `shop_id` = the OPENING BRANCH, `business_id` = the business root. The interest policy is
 *                   SNAPSHOTTED (method, rate/fixed amount, day count, allocation, minimum charge, grace, rounding): a later
 *                   change of the shop's settings never changes an existing loan. `principal` and `maturity_date` are the
 *                   OPENING values; current balances and maturity always come from the pure library replaying the events.
 *                   Immutable except two one-way updates: attach the opening journal once, and close once
 *                   (active -> redeemed | forfeited | cancelled with closed_on/closed_by).
 *  mortgage_items   the pledged pieces (weights in grams, 5 decimals; purity code + fineness snapshot). Immutable.
 *  mortgage_events  APPEND-ONLY history (payment, interest_accrual, renewal, extension, principal_increase, redemption,
 *                   forfeiture, cancellation) with the principal / interest split the library produced and the journal.
 *                   Never updated, never deleted (triggers, even for raw SQL). One accrual per mortgage and date (UNIQUE).
 */
return new class extends Migration
{
    private const KEEP = ['shop_id', 'business_id', 'number', 'client_uuid', 'party_id', 'start_date', 'maturity_date', 'principal',
        'interest_method', 'monthly_rate_percent', 'fixed_monthly_amount', 'day_count', 'allocation', 'capitalization',
        'minimum_charge_days', 'grace_days', 'rounding_scale', 'rounding_mode', 'disbursed_via', 'agreement_text', 'receipt_text',
        'notes', 'created_by', 'created_at'];

    public function up(): void
    {
        Schema::create('mortgages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();          // opening branch
            $table->foreignId('business_id')->constrained('shops')->restrictOnDelete();      // business root
            $table->string('number', 40);
            $table->string('client_uuid', 64);
            $table->unsignedBigInteger('party_id');                                         // customer; no FK (parties are never hard-deleted once used)
            $table->date('start_date');
            $table->date('maturity_date');                                                  // the maturity agreed at opening
            $table->decimal('principal', 16, 2);                                            // opening principal
            // ---- policy snapshot (library enums; nothing defaults here)
            $table->string('interest_method', 30);
            $table->decimal('monthly_rate_percent', 9, 4)->nullable();
            $table->decimal('fixed_monthly_amount', 16, 2)->nullable();
            $table->string('day_count', 20);
            $table->string('allocation', 20);
            $table->string('capitalization', 10);
            $table->unsignedInteger('minimum_charge_days');
            $table->unsignedInteger('grace_days');
            $table->unsignedTinyInteger('rounding_scale');
            $table->string('rounding_mode', 12);
            // ----
            $table->string('disbursed_via', 12);                                            // cash | bank | bkash | nagad
            $table->text('agreement_text')->nullable();                                     // shop's configured wording, snapshotted
            $table->text('receipt_text')->nullable();
            $table->string('notes', 500)->nullable();
            $table->string('status', 12)->default('active');
            $table->foreignId('journal_id')->nullable()->constrained('journals')->restrictOnDelete();
            $table->date('closed_on')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('close_reason', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['business_id', 'number'], 'mortgages_number_unique');
            $table->unique(['business_id', 'client_uuid'], 'mortgages_client_uuid_unique');
            $table->index(['shop_id', 'status']);
            $table->index(['business_id', 'party_id']);
        });

        Schema::create('mortgage_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mortgage_id')->constrained('mortgages')->restrictOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();          // = the mortgage's branch (CHECK)
            $table->string('description', 255);
            $table->unsignedBigInteger('purity_id')->nullable();
            $table->string('purity_code', 20);
            $table->decimal('fineness', 12, 10);
            $table->decimal('gross_weight', 16, 5);
            $table->decimal('stone_weight', 16, 5);
            $table->decimal('net_weight', 16, 5);
            $table->decimal('fine_weight', 16, 5);
            $table->decimal('appraised_value', 16, 2)->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('mortgage_id');
        });

        Schema::create('mortgage_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mortgage_id')->constrained('mortgages')->restrictOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();          // the branch that recorded it
            $table->foreignId('business_id')->constrained('shops')->restrictOnDelete();
            $table->unsignedInteger('seq');                                                 // 1, 2, 3 ... per mortgage, in application order
            $table->string('type', 20);
            $table->date('event_date');
            $table->decimal('amount', 16, 2)->default(0);
            $table->decimal('principal_part', 16, 2)->default(0);
            $table->decimal('interest_part', 16, 2)->default(0);
            $table->date('new_maturity')->nullable();
            $table->boolean('interest_settled')->default(false);
            $table->string('allocation', 20)->nullable();                                   // per-payment override, null = policy
            $table->string('method', 12)->nullable();                                       // cash | bank | bkash | nagad
            $table->string('reference', 120)->nullable();
            $table->string('note', 500)->nullable();
            $table->string('accrual_key', 40)->nullable();                                  // "<mortgage>:<date>" for interest_accrual
            $table->string('client_uuid', 64)->nullable();
            $table->foreignId('journal_id')->nullable()->constrained('journals')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['mortgage_id', 'seq'], 'mortgage_events_seq_unique');
            $table->unique('accrual_key', 'mortgage_events_accrual_unique');
            $table->unique(['business_id', 'client_uuid'], 'mortgage_events_client_uuid_unique');
            $table->index(['mortgage_id', 'event_date']);
        });

        $this->guards();
    }

    public function down(): void
    {
        foreach (['mortgage_events', 'mortgage_items', 'mortgages'] as $t) {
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

        $mortgageRules = [
            'mortgages_principal_positive' => 'NEW.principal > 0',
            'mortgages_maturity_after_start' => 'NEW.maturity_date > NEW.start_date',
            'mortgages_status_allowed' => "NEW.status = 'active'",
            'mortgages_method' => "NEW.interest_method IN ('simple_on_outstanding','flat_on_original','fixed_per_month')",
            'mortgages_rate_present' => "(NEW.interest_method = 'fixed_per_month' AND NEW.fixed_monthly_amount IS NOT NULL AND NEW.monthly_rate_percent IS NULL)"
                ." OR (NEW.interest_method <> 'fixed_per_month' AND NEW.monthly_rate_percent IS NOT NULL AND NEW.fixed_monthly_amount IS NULL)",
            'mortgages_day_count' => "NEW.day_count IN ('thirty_day_month','actual_365')",
            'mortgages_allocation' => "NEW.allocation IN ('interest_first','principal_first')",
            // capitalisation (interest on interest) is never stored: the module refuses it (07_MORTGAGE.md)
            'mortgages_no_capitalisation' => "NEW.capitalization = 'none'",
            'mortgages_disbursed_via' => "NEW.disbursed_via IN ('cash','bank','bkash','nagad')",
            'mortgages_branch_in_business' => 'EXISTS (SELECT 1 FROM shops s WHERE s.id = NEW.shop_id AND COALESCE(s.parent_shop_id, s.id) = NEW.business_id)',
        ];
        $itemRules = [
            'mortgage_items_same_branch' => 'EXISTS (SELECT 1 FROM mortgages m WHERE m.id = NEW.mortgage_id AND m.shop_id = NEW.shop_id)',
            'mortgage_items_fine_positive' => 'NEW.fine_weight > 0',
            'mortgage_items_net_positive' => 'NEW.net_weight > 0',
        ];
        $eventRules = [
            'mortgage_events_type' => "NEW.type IN ('payment','interest_accrual','renewal','extension','principal_increase','redemption','forfeiture','cancellation')",
            'mortgage_events_same_business' => 'EXISTS (SELECT 1 FROM mortgages m WHERE m.id = NEW.mortgage_id AND m.business_id = NEW.business_id)',
            'mortgage_events_not_negative' => 'NEW.amount >= 0 AND NEW.principal_part >= 0 AND NEW.interest_part >= 0',
            'mortgage_events_mortgage_open' => "EXISTS (SELECT 1 FROM mortgages m WHERE m.id = NEW.mortgage_id AND m.status = 'active')",
        ];

        foreach (['mortgages' => $mortgageRules, 'mortgage_items' => $itemRules, 'mortgage_events' => $eventRules] as $table => $rules) {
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

        foreach (['mortgage_items', 'mortgage_events'] as $table) {
            DB::unprepared($mysql
                ? "CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} rows are immutable'"
                : "CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, '{$table} rows are immutable'); END");
        }

        $same = fn (string $c) => $mysql ? "NOT (NEW.{$c} <=> OLD.{$c})" : "NEW.{$c} IS NOT OLD.{$c}";
        $changed = implode(' OR ', array_map($same, self::KEEP));
        $closeUntouched = "NEW.status = OLD.status AND NEW.closed_on IS NULL AND NEW.closed_by IS NULL AND NEW.close_reason IS NULL";
        // exactly two legal updates: attach the opening journal once; close once (active -> terminal)
        $attach = "(OLD.journal_id IS NULL AND NEW.journal_id IS NOT NULL AND OLD.status = 'active' AND {$closeUntouched})";
        $close = "(OLD.journal_id IS NOT NULL AND NEW.journal_id = OLD.journal_id AND OLD.status = 'active'"
            ." AND NEW.status IN ('redeemed','forfeited','cancelled') AND NEW.closed_on IS NOT NULL AND NEW.closed_by IS NOT NULL)";
        $immutable = 'mortgages are immutable: only attaching the opening journal and one closing are allowed';

        DB::unprepared($mysql
            ? "CREATE TRIGGER mortgages_guard_update BEFORE UPDATE ON mortgages FOR EACH ROW BEGIN
                   IF {$changed} OR NOT ({$attach} OR {$close}) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$immutable}'; END IF;
               END"
            : "CREATE TRIGGER mortgages_guard_update BEFORE UPDATE ON mortgages BEGIN
                   SELECT RAISE(ABORT, '{$immutable}') WHERE {$changed} OR NOT ({$attach} OR {$close});
               END");
    }
};
