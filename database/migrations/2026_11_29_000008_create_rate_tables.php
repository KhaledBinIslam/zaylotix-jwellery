<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Purities (22K, 21K, 18K, custom …) and the gold/silver RATE BOOK.
 *
 * Both are business-level data: `shop_id` holds the BUSINESS ROOT (main shop) for purities, and the creating shop
 * for rates (a branch override carries `branch_id`). Rates are APPEND-ONLY by construction: a rate is never edited
 * or deleted — a correction is a newer rate — and only its approval status may move (pending → approved/rejected,
 * one way, enforced by a trigger). Invoices copy the rate they used, so nothing here is ever read back to
 * "re-price" history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();          // business root
            $table->string('code', 20);                                                      // "22K", "TRAD" …
            $table->string('label_bn');
            $table->string('label_en');
            $table->enum('metal', ['gold', 'silver'])->default('gold');
            $table->decimal('karat', 5, 2)->nullable();
            // fraction of pure metal, 0 < f <= 1 (22K = 0.9166666667). NULL = "not configured yet": the
            // shop must set it (we never guess the fineness of "traditional" gold or of silver).
            $table->decimal('fineness', 12, 10)->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->unique(['shop_id', 'code']);
        });

        Schema::create('gold_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();
            $table->foreignId('purity_id')->constrained('purities')->restrictOnDelete();
            // NULL = business-wide; set = an override for that single branch (needs rates.override_branch)
            $table->foreignId('branch_id')->nullable()->constrained('shops')->restrictOnDelete();
            $table->decimal('rate_per_bhori', 16, 2);
            $table->timestamp('effective_at');
            $table->string('source', 20)->default('manual');            // manual | bajus | api
            $table->string('source_url', 500)->nullable();
            $table->string('note', 255)->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('reject_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'purity_id', 'status', 'effective_at']);
            $table->index(['branch_id', 'purity_id']);
        });

        $this->createRateTriggers();
    }

    public function down(): void
    {
        Schema::dropIfExists('gold_rates');
        Schema::dropIfExists('purities');
    }

    /**
     * A rate row is immutable except for its decision: the amount, purity, branch, effective time and creator can
     * never change, a decided rate can never be re-decided, and no rate can be deleted.
     */
    private function createRateTriggers(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $frozen = ['purity_id', 'branch_id', 'rate_per_bhori', 'effective_at', 'source', 'source_url', 'note', 'created_by', 'shop_id'];

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $changed = implode(' OR ', array_map(fn ($c) => "NOT (OLD.`{$c}` <=> NEW.`{$c}`)", $frozen));
            DB::unprepared("CREATE TRIGGER gold_rates_guard_update BEFORE UPDATE ON gold_rates FOR EACH ROW
                BEGIN
                    IF {$changed} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'gold_rates: a rate cannot be edited — enter a new rate'; END IF;
                    IF OLD.status <> 'pending' AND NEW.status <> OLD.status THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'gold_rates: a decided rate cannot be re-decided'; END IF;
                END");
            DB::unprepared("CREATE TRIGGER gold_rates_no_delete BEFORE DELETE ON gold_rates FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'gold_rates: rates cannot be deleted'");
        } elseif ($driver === 'sqlite') {
            $changed = implode(' OR ', array_map(fn ($c) => "OLD.\"{$c}\" IS NOT NEW.\"{$c}\"", $frozen));
            DB::unprepared("CREATE TRIGGER gold_rates_guard_update BEFORE UPDATE ON gold_rates
                BEGIN
                    SELECT RAISE(ABORT, 'gold_rates: a rate cannot be edited — enter a new rate') WHERE {$changed};
                    SELECT RAISE(ABORT, 'gold_rates: a decided rate cannot be re-decided') WHERE OLD.status <> 'pending' AND NEW.status <> OLD.status;
                END");
            DB::unprepared("CREATE TRIGGER gold_rates_no_delete BEFORE DELETE ON gold_rates
                BEGIN SELECT RAISE(ABORT, 'gold_rates: rates cannot be deleted'); END");
        }
    }
};
