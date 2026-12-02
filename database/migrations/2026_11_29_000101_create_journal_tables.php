<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The books: dual-unit (money + fine gold) double-entry journals. Written ONLY by App\Support\Ledger\LedgerService.
 *
 *  journal_counters     one row per business; `last_number` is locked FOR UPDATE inside the posting transaction,
 *                       so journal numbers are unique and gapless (a rolled-back post releases its number).
 *                       This is the only MUTABLE ledger table.
 *  journals             header. shop_id = business root; branch_id = the branch whose books it belongs to (NULL =
 *                       not branch specific). UNIQUE(shop_id, number), UNIQUE(shop_id, idempotency_key),
 *                       UNIQUE(reversal_of_id): a journal can be reversed once (reversing a reversal is allowed —
 *                       it is a different journal).
 *  journal_money_lines  BDT lines, DECIMAL(16,2), side 'D' | 'C', amount > 0.
 *  journal_gold_lines   gold lines, DECIMAL(16,5) grams, direction 'in' | 'out', 0 < fine <= weight (the library's
 *                       GoldLine rule: a purity cannot exceed 100 %). `purity` is the purity CODE (e.g. "22K").
 *
 * party_id has NO foreign key: parties (customers, suppliers, karigars …) live in another module's table.
 *
 * IMMUTABILITY at the database: BEFORE UPDATE / BEFORE DELETE triggers on journals and both line tables reject
 * every change (MySQL/MariaDB and SQLite, so the test-suite exercises the real mechanism). Corrections are
 * reversing journals. Value rules (amount > 0, side/direction values, fine <= weight) are CHECK constraints on
 * MySQL/MariaDB and BEFORE INSERT triggers on SQLite (SQLite cannot add a CHECK after CREATE TABLE; the rows can
 * never be updated, so checking on insert is equivalent).
 *
 * Honest limit: a database account holding DROP/TRUNCATE/ALTER can still destroy these tables or their triggers
 * (TRUNCATE fires no trigger). Production must run the application with a restricted runtime user that lacks
 * those privileges, and keep migrations on a separate account. `php artisan zaylotix:ledger:verify` recomputes
 * every invariant from the rows to detect damage after the fact.
 */
return new class extends Migration
{
    private const IMMUTABLE = ['journals', 'journal_money_lines', 'journal_gold_lines'];

    public function up(): void
    {
        Schema::create('journal_counters', function (Blueprint $table) {
            $table->unsignedBigInteger('shop_id')->primary();
            $table->foreign('shop_id')->references('id')->on('shops')->restrictOnDelete();
            $table->unsignedBigInteger('last_number')->default(0);
        });

        Schema::create('journals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();            // business root
            $table->foreignId('branch_id')->nullable()->constrained('shops')->restrictOnDelete();
            $table->unsignedBigInteger('number');
            $table->date('accounting_date');
            $table->timestamp('posted_at', 6);
            $table->text('memo');
            $table->string('source_type', 64)->nullable();
            $table->string('source_id', 64)->nullable();
            $table->string('idempotency_key', 191)->nullable();
            $table->foreignId('reversal_of_id')->nullable()->constrained('journals')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('impersonator_admin_id')->nullable();   // platform admin acting as the user, if any

            $table->unique(['shop_id', 'number']);
            $table->unique(['shop_id', 'idempotency_key']);
            $table->unique('reversal_of_id');
            $table->index(['shop_id', 'accounting_date']);
            $table->index(['shop_id', 'source_type', 'source_id']);
        });

        Schema::create('journal_money_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_id')->constrained('journals')->restrictOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();            // business root
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
            $table->char('side', 1);                         // 'D' | 'C'
            $table->decimal('amount', 16, 2);
            $table->string('party_type', 16)->nullable();
            $table->unsignedBigInteger('party_id')->nullable();
            $table->string('memo', 255)->nullable();

            $table->index(['shop_id', 'account_id']);
            $table->index(['shop_id', 'party_type', 'party_id']);
            $table->index('journal_id');
        });

        Schema::create('journal_gold_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_id')->constrained('journals')->restrictOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();            // business root
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('direction', 3);                  // 'in' | 'out'
            $table->string('purity', 16);                    // purity CODE, e.g. "22K"
            $table->decimal('weight_grams', 16, 5);
            $table->decimal('fine_grams', 16, 5);
            $table->string('party_type', 16)->nullable();
            $table->unsignedBigInteger('party_id')->nullable();
            $table->string('memo', 255)->nullable();

            $table->index(['shop_id', 'account_id']);
            $table->index(['shop_id', 'party_type', 'party_id']);
            $table->index('journal_id');
        });

        $this->createValueChecks();
        $this->createImmutabilityTriggers();
    }

    public function down(): void
    {
        // dropping a table drops its triggers
        Schema::dropIfExists('journal_gold_lines');
        Schema::dropIfExists('journal_money_lines');
        Schema::dropIfExists('journals');
        Schema::dropIfExists('journal_counters');
    }

    private function createValueChecks(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE journal_money_lines ADD CONSTRAINT jml_side_check CHECK (side IN ('D','C'))");
            DB::statement('ALTER TABLE journal_money_lines ADD CONSTRAINT jml_amount_positive CHECK (amount > 0)');
            DB::statement("ALTER TABLE journal_gold_lines ADD CONSTRAINT jgl_direction_check CHECK (direction IN ('in','out'))");
            DB::statement('ALTER TABLE journal_gold_lines ADD CONSTRAINT jgl_weight_positive CHECK (weight_grams > 0)');
            DB::statement('ALTER TABLE journal_gold_lines ADD CONSTRAINT jgl_fine_positive CHECK (fine_grams > 0)');
            DB::statement('ALTER TABLE journal_gold_lines ADD CONSTRAINT jgl_fine_not_above_weight CHECK (fine_grams <= weight_grams)');
        } elseif ($driver === 'sqlite') {
            // CAST: in SQLite a TEXT value compares greater than any number, so compare numerically on purpose
            DB::unprepared("CREATE TRIGGER journal_money_lines_check_insert BEFORE INSERT ON journal_money_lines BEGIN
                SELECT RAISE(ABORT, 'journal_money_lines: side must be D or C') WHERE NEW.side NOT IN ('D','C') OR NEW.side IS NULL;
                SELECT RAISE(ABORT, 'journal_money_lines: amount must be greater than zero') WHERE NEW.amount IS NULL OR CAST(NEW.amount AS REAL) <= 0;
            END");
            DB::unprepared("CREATE TRIGGER journal_gold_lines_check_insert BEFORE INSERT ON journal_gold_lines BEGIN
                SELECT RAISE(ABORT, 'journal_gold_lines: direction must be in or out') WHERE NEW.direction NOT IN ('in','out') OR NEW.direction IS NULL;
                SELECT RAISE(ABORT, 'journal_gold_lines: weight_grams must be greater than zero') WHERE NEW.weight_grams IS NULL OR CAST(NEW.weight_grams AS REAL) <= 0;
                SELECT RAISE(ABORT, 'journal_gold_lines: fine_grams must be greater than zero') WHERE NEW.fine_grams IS NULL OR CAST(NEW.fine_grams AS REAL) <= 0;
                SELECT RAISE(ABORT, 'journal_gold_lines: fine_grams cannot exceed weight_grams') WHERE CAST(NEW.fine_grams AS REAL) > CAST(NEW.weight_grams AS REAL);
            END");
        }
    }

    private function createImmutabilityTriggers(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        foreach (self::IMMUTABLE as $table) {
            $msg = "{$table} is append-only: posted ledger rows cannot be changed or deleted (post a reversal)";

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::unprepared("CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$msg}'");
                DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$msg}'");
            } elseif ($driver === 'sqlite') {
                DB::unprepared("CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, '{$msg}'); END");
                DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, '{$msg}'); END");
            }
            // other drivers are refused by DatabaseGuard before a migration can reach here
        }
    }
};
