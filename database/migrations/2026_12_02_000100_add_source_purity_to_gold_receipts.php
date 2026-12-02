<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Karat change in manufacturing (08_KARIGAR.md): a receipt line records WHICH issued purity it consumed and how much of
 * that purity's weight. The fine consumed always equals the line's own fine (conservation on fine grams); the alloy the
 * karigar adds is not gold and is not booked. NULL on rows written before this column existed = same purity, same weight.
 * Additive only (nullable columns); the table stays append-only — its existing triggers are untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gold_receipts', function (Blueprint $table) {
            $table->string('source_purity_code', 20)->nullable()->after('fine');
            $table->decimal('source_fineness', 12, 10)->nullable()->after('source_purity_code');
            $table->decimal('source_weight', 16, 5)->nullable()->after('source_fineness');
        });
    }

    public function down(): void
    {
        Schema::table('gold_receipts', function (Blueprint $table) {
            $table->dropColumn(['source_purity_code', 'source_fineness', 'source_weight']);
        });
    }
};
