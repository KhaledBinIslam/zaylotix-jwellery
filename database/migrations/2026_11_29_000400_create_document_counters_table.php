<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gapless document numbers (invoices first; later receipts, purchase vouchers …). One row per
 * (business, branch, document type, series). The number is taken under SELECT … FOR UPDATE inside the same
 * transaction that writes the document, so a rolled-back document gives its number back: no gaps, no duplicates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_counters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('shops')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('shops')->restrictOnDelete();
            $table->string('type', 30);
            $table->string('series', 30)->default('');
            $table->unsignedBigInteger('last_number')->default(0);
            $table->timestamps();

            $table->unique(['business_id', 'branch_id', 'type', 'series'], 'document_counters_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_counters');
    }
};
