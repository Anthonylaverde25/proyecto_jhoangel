<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One WhatsApp conversation per number: who writes, which company is active and the message that
 * waits for the company to be chosen. A conversation restarts after a period of silence; the row
 * is reused and only its state is reset.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_conversations', function (Blueprint $table): void {
            $table->id();
            $table->string('wa_id', 20)->unique(); // E.164 digits without '+', as Meta sends it
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('active_company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->string('profile_name', 150)->nullable(); // WhatsApp profile name, informative only
            $table->unsignedBigInteger('pending_message_id')->nullable(); // FK added with whatsapp_messages
            $table->timestamp('company_selected_at')->nullable();
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_conversations');
    }
};
