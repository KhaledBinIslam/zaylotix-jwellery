<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Halkhata / CRM: every reminder or greeting a user produced for a customer (docs/jewellery/12_HALKHATA.md).
 *
 *  - One row per message per customer, written at the moment the user acted: opened a wa.me link, copied the text,
 *    or sent it through the shop's own WhatsApp Business API credentials (status sent | failed).
 *  - APPEND-ONLY at the database: BEFORE UPDATE / BEFORE DELETE triggers reject any change (MySQL/MariaDB and SQLite,
 *    same mechanism as audit_logs), so "when was this customer last reminded" cannot be rewritten afterwards.
 *  - `text` is the exact text that was produced (snapshot), never re-rendered later. No secret is ever stored here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();    // the acting branch
            $table->unsignedBigInteger('business_id');                                // tenant root
            $table->foreignId('party_id')->constrained('parties')->restrictOnDelete();
            $table->string('purpose', 20);                                             // reminder | birthday | anniversary
            $table->string('channel', 20);                                             // wa_link | whatsapp_api | copied
            $table->string('template_key', 60);
            $table->text('text');
            $table->string('phone', 20)->nullable();                                   // the number the message was addressed to (8801…)
            $table->string('status', 20);                                              // opened | copied | sent | failed
            $table->string('provider_message_id', 191)->nullable();
            $table->string('error', 255)->nullable();
            $table->foreignId('sent_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at', 6);

            $table->index(['business_id', 'party_id', 'id']);
            $table->index(['business_id', 'created_at']);
        });

        $driver = Schema::getConnection()->getDriverName();
        $msg = 'customer_messages is append-only: rows cannot be changed or deleted';
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared("CREATE TRIGGER customer_messages_no_update BEFORE UPDATE ON customer_messages FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$msg}'");
            DB::unprepared("CREATE TRIGGER customer_messages_no_delete BEFORE DELETE ON customer_messages FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$msg}'");
        } elseif ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER customer_messages_no_update BEFORE UPDATE ON customer_messages BEGIN SELECT RAISE(ABORT, '{$msg}'); END");
            DB::unprepared("CREATE TRIGGER customer_messages_no_delete BEFORE DELETE ON customer_messages BEGIN SELECT RAISE(ABORT, '{$msg}'); END");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_messages');
    }
};
