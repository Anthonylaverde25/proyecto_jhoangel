<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Potreros 2.9 (P27): every N days the person responsible for a running natural service is asked by
 * WhatsApp whether the batches and the bulls are still together where the system says.
 *
 * - companies.service_reminder_days: N per company (15 by default, 0 = off), Configuración → Hacienda.
 * - service_order_reminders: one row per reminder, with its answer. Two in a row without an answer
 *   raise a novedad on the order.
 * - whatsapp_messages.choice_id: the id of the tapped button, so an answer finds its reminder.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->unsignedSmallInteger('service_reminder_days')->default(15)
                ->comment('Days between service location reminders; 0 = off');
        });

        Schema::create('service_order_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('service_order_id')->constrained('service_orders')->cascadeOnDelete();
            $table->foreignId('recipient_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('sent_on');
            $table->string('channel', 12)->comment('WHATSAPP, LOG, NONE');
            $table->string('status', 14)->comment('SENT, CONFIRMED, CHANGES, UNANSWERED, NO_RECIPIENT');
            $table->string('wamid', 128)->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();

            $table->index(['service_order_id', 'sent_on'], 'idx_sor_order_sent');
        });

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->string('choice_id', 100)->nullable()->after('body');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropColumn('choice_id');
        });

        Schema::dropIfExists('service_order_reminders');

        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('service_reminder_days');
        });
    }
};
