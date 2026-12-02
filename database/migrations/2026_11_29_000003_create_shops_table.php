<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A jewellery BUSINESS (main shop, parent_shop_id = null) or one of its BRANCHES (child row).
 *
 * Tenant model: the main shop is the tenant root; all business-scoped tables carry `shop_id`
 * pointing at the shop row that created/holds the record, and BusinessScope resolves a branch to
 * its root. parent_shop_id is RESTRICT on delete — deleting a main shop must never silently turn
 * its branches into independent businesses (the inherited POS schema used SET NULL, which did).
 *
 * Per-shop business rules (VAT, rounding, rate approval, interest defaults …) live in `settings`
 * (JSON) and have NO built-in legal/tax defaults.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_shop_id')->nullable()->constrained('shops')->restrictOnDelete();
            $table->foreignId('brought_by_ambassador_id')->nullable()->constrained('ambassadors')->nullOnDelete();
            $table->boolean('billing_follows_parent')->default(false);

            $table->string('name');
            $table->string('name_en')->nullable();
            $table->string('owner_name')->nullable();
            $table->string('phone')->unique();
            $table->string('email')->nullable();
            $table->string('website')->nullable();
            $table->string('address', 500)->nullable();
            $table->string('area')->nullable();
            $table->string('logo_path')->nullable();

            // legal identifiers (printed on documents; never validated against a hard-coded format)
            $table->string('trade_license_no', 100)->nullable();
            $table->string('tin_no', 100)->nullable();
            $table->string('bin_no', 100)->nullable();
            $table->string('receipt_footer', 500)->nullable();

            $table->string('lang', 2)->default('bn');

            // SaaS subscription
            $table->string('plan')->default('trial');
            $table->enum('account_type', ['demo', 'trial', 'paid', 'internal'])->default('paid')->index();
            $table->decimal('monthly_fee', 10, 2)->nullable();
            $table->unsignedInteger('staff_limit')->nullable();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->date('subscription_start')->nullable();
            $table->date('subscription_expiry')->nullable();
            $table->timestamp('onboarded_at')->nullable();

            $table->json('settings')->nullable();
            $table->timestamps();

            $table->index(['status', 'subscription_expiry']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shops');
    }
};
