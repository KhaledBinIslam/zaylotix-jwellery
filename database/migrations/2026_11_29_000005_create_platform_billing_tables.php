<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Feature catalogue / per-shop grants, subscription billing, platform gateway credentials and site-wide settings. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('features', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('label_bn');
            $table->string('label_en');
            $table->string('category')->default('general');
            $table->text('description')->nullable();
            $table->decimal('monthly_price', 10, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('shop_features', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('feature_id')->constrained('features')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'feature_id']);
        });

        // The platform's OWN merchant accounts (used to take subscription payments from shops).
        Schema::create('platform_gateway_credentials', function (Blueprint $table) {
            $table->id();
            $table->string('provider')->unique();
            $table->text('credentials');           // encrypted by the model cast
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });

        Schema::create('gateway_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('provider', ['bkash', 'nagad', 'sslcommerz']);
            $table->string('reference')->unique();
            $table->string('gateway_transaction_id')->nullable();
            $table->decimal('amount', 12, 2);
            $table->enum('status', ['pending', 'completed', 'failed'])->default('pending');
            $table->json('checkout_payload');
            $table->timestamps();

            $table->index(['shop_id', 'status']);
        });

        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('gateway_payment_id')->nullable()->constrained('gateway_payments')->nullOnDelete();
            $table->string('plan');
            $table->decimal('amount', 12, 2);
            $table->string('month')->index();
            $table->string('method')->default('cash');
            $table->date('paid_on');
            $table->date('next_due')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();
        });

        Schema::create('site_settings', function (Blueprint $table) {
            $table->id();
            $table->string('logo_path')->nullable();
            $table->unsignedInteger('reminder_days')->default(3);
            // No public landing page, self-sign-up or app-store link exist in this product: the platform
            // administrator creates every business. Their old switches/fields are deliberately not carried over.
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_settings');
        Schema::dropIfExists('subscription_payments');
        Schema::dropIfExists('gateway_payments');
        Schema::dropIfExists('platform_gateway_credentials');
        Schema::dropIfExists('shop_features');
        Schema::dropIfExists('features');
    }
};
