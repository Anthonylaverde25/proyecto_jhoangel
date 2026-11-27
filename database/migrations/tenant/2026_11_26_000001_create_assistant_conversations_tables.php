<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-conversation persistence for the web virtual assistant.
 *
 * Scoped strictly to (company_id, user_id) inside each tenant database so each user can run,
 * resume, archive and search multiple concurrent conversation threads per company.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_conversations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 160);
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'user_id', 'archived_at', 'last_message_at'], 'asst_conv_scope_active_idx');
        });

        Schema::create('assistant_messages', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('assistant_conversation_id')->constrained('assistant_conversations')->cascadeOnDelete();
            $table->string('role', 16); // user | assistant | error
            $table->text('content');
            $table->json('blocks')->nullable();
            $table->json('tools_used')->nullable();
            $table->boolean('grounded')->default(false);
            $table->string('model', 100)->nullable();
            $table->timestamps();

            $table->index(['assistant_conversation_id', 'id'], 'asst_msg_conv_order_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_messages');
        Schema::dropIfExists('assistant_conversations');
    }
};
