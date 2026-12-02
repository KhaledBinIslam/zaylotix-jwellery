<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The tenant audit trail — append-only and tamper-evident.
 *
 *  - IMMUTABLE at the database: BEFORE UPDATE / BEFORE DELETE triggers reject any change (MySQL/MariaDB
 *    and SQLite, so the test-suite exercises the real mechanism). The model also refuses, but a trigger
 *    protects against raw SQL and other code paths.
 *  - TAMPER-EVIDENT: each row stores `hash` = SHA-256 over its content and the previous row's hash within
 *    the same business (`business_id`), so deleting or editing a row anywhere breaks every later hash.
 *    `php artisan zaylotix:audit:verify` re-computes the chain.
 *  - Rows are never removed with their shop: shop_id/user_id are RESTRICT, so a business or user that has
 *    audit history cannot be deleted (Shop::hasFinancialHistory() counts this table).
 *
 * Honest limit: a database account holding DROP/TRUNCATE/ALTER can still destroy the table or its triggers
 * (TRUNCATE does not fire triggers). Production should run the app with a runtime user that lacks those
 * privileges and keep migrations on a separate account — documented in docs/jewellery/.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id');                 // tenant root (main shop id) — the hash-chain key
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();   // the acting branch
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('impersonator_admin_id')->nullable();          // platform admin acting as the user, if any
            $table->string('action', 80);
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('description');
            // LONGTEXT, deliberately NOT json(): MySQL 8's native JSON type re-serialises documents
            // (reorders keys, normalises whitespace), which would change the bytes the hash covers and
            // raise false tamper alarms. The text keeps the exact canonical JSON that was hashed.
            $table->longText('meta')->nullable();
            $table->boolean('sensitive')->default(false);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at', 6);
            $table->char('prev_hash', 64)->nullable();
            $table->char('hash', 64)->unique();

            $table->index(['business_id', 'id']);
            $table->index(['shop_id', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
            $table->index(['action', 'created_at']);
        });

        $this->createImmutabilityTriggers();
    }

    public function down(): void
    {
        // dropping the table drops its triggers
        Schema::dropIfExists('audit_logs');
    }

    private function createImmutabilityTriggers(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $msg = 'audit_logs is append-only: rows cannot be changed or deleted';

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared("CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$msg}'");
            DB::unprepared("CREATE TRIGGER audit_logs_no_delete BEFORE DELETE ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$msg}'");
        } elseif ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs BEGIN SELECT RAISE(ABORT, '{$msg}'); END");
            DB::unprepared("CREATE TRIGGER audit_logs_no_delete BEFORE DELETE ON audit_logs BEGIN SELECT RAISE(ABORT, '{$msg}'); END");
        }
        // other drivers are refused by DatabaseGuard before a migration can reach here
    }
};
