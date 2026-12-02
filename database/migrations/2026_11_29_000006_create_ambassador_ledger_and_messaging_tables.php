<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ambassador_commissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ambassador_id')->constrained('ambassadors')->cascadeOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->enum('type', ['one_time', 'recurring']);
            $table->decimal('amount', 10, 2);
            $table->string('month', 7)->nullable();
            $table->foreignId('subscription_payment_id')->nullable()->constrained('subscription_payments')->nullOnDelete();
            $table->enum('status', ['unpaid', 'paid'])->default('unpaid');
            $table->dateTime('paid_at')->nullable();
            $table->foreignId('paid_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamps();

            $table->index(['ambassador_id', 'month']);
        });

        Schema::create('ambassador_shop_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('ambassador_id')->constrained('ambassadors')->cascadeOnDelete();
            $table->dateTime('assigned_at');
            $table->dateTime('unassigned_at')->nullable();
            $table->foreignId('assigned_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'unassigned_at']);
        });

        // WhatsApp Business (Meta Cloud API): the SHOP's own credentials (encrypted by the model) and saved snippets.
        Schema::create('whatsapp_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->unique()->constrained('shops')->cascadeOnDelete();
            $table->text('credentials');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('whatsapp_message_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->string('label');
            $table->string('send_type');
            $table->string('template_name')->nullable();
            $table->string('language_code')->nullable();
            $table->text('message')->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'label']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_message_templates');
        Schema::dropIfExists('whatsapp_credentials');
        Schema::dropIfExists('ambassador_shop_assignments');
        Schema::dropIfExists('ambassador_commissions');
    }
};
