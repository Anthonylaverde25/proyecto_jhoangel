<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every message of a WhatsApp conversation, inbound and outbound.
 *
 * It is the history the agent receives (WhatsApp has no session of its own), the idempotency guard
 * against Meta retries (unique wamid) and the audit of what the channel did, in which company.
 * Audio is never stored: an inbound voice note keeps only its transcription in `body`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('whatsapp_conversation_id')->constrained('whatsapp_conversations')->cascadeOnDelete();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete(); // company the turn ran in
            $table->string('wamid', 128)->nullable()->unique(); // Meta message id; null until an outbound is accepted
            $table->string('direction', 3); // in | out
            $table->string('kind', 20); // text | audio | button | list | unsupported
            $table->text('body')->nullable(); // text, transcription, choice or reply
            $table->string('status', 20); // in: received | pending_company | answered | failed · out: sent | delivered | read | failed
            $table->string('error', 255)->nullable();
            $table->unsignedSmallInteger('audio_seconds')->nullable();
            $table->json('tools_used')->nullable();
            $table->boolean('grounded')->nullable();
            $table->timestamp('meta_timestamp')->nullable(); // when WhatsApp says it was sent
            $table->timestamps();

            $table->index(['whatsapp_conversation_id', 'created_at'], 'whatsapp_messages_history_idx');
            $table->index(['direction', 'status'], 'whatsapp_messages_status_idx');
        });

        Schema::table('whatsapp_conversations', function (Blueprint $table): void {
            $table->foreign('pending_message_id')->references('id')->on('whatsapp_messages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_conversations', function (Blueprint $table): void {
            $table->dropForeign(['pending_message_id']);
        });

        Schema::dropIfExists('whatsapp_messages');
    }
};
