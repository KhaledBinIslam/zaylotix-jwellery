<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parties: customers, suppliers (mahajan) and karigars share one record, told apart by role flags.
 *
 * Business-level data: `shop_id` is the BUSINESS ROOT, so every branch sees the same people. There are NO balance
 * or due columns — money and fine-gold balances are derived from the ledger. No unique constraint on phone
 * (families share numbers); duplicates are warned about by the application and confirmed by the user.
 * `nid` is stored encrypted (Laravel `encrypted` cast); ciphertext is longer than the plain value, hence TEXT.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();   // business root
            $table->string('name');
            $table->string('name_en')->nullable();
            $table->string('phone', 32)->nullable();                 // as typed (trimmed)
            $table->string('phone_digits', 20)->nullable();          // derived: digits only, +880/880 folded to 0
            $table->string('phone2', 32)->nullable();
            $table->string('email')->nullable();
            $table->string('address', 500)->nullable();
            $table->string('area')->nullable();
            $table->text('nid')->nullable();                         // encrypted
            $table->date('birthday')->nullable();
            $table->date('anniversary')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_customer')->default(false);
            $table->boolean('is_supplier')->default(false);
            $table->boolean('is_karigar')->default(false);
            $table->boolean('is_active')->default(true);
            $table->decimal('credit_limit', 16, 2)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'name']);
            $table->index(['shop_id', 'phone_digits']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parties');
    }
};
