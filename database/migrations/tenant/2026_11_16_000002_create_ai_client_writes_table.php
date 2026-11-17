<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Traceability of AI writes: one row per record an AI channel (assistant, mcp, whatsapp) created
 * or changed. Rows of one request share operation_id. The channel is derived by api-laravel from
 * the request's token, never sent by ai-agent. The subject is the record a person recognises
 * (caravan, item document, service order, task); `summary` and `details` keep what was recorded.
 * An audit trail: rows stay when the record is later voided, the user removed or the connection revoked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_client_writes', function (Blueprint $table): void {
            $table->id();
            $table->uuid('operation_id');
            $table->string('channel', 20);        // assistant | mcp | whatsapp
            $table->string('action', 40);         // weighing.record, death.record, task.create…
            $table->string('subject_type', 40);   // caravan | item_document | service_order | task
            $table->unsignedBigInteger('subject_id');
            $table->string('subject_label', 150);
            $table->string('summary', 255);
            $table->json('details')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('mcp_connection_id')->nullable()->constrained('mcp_connections')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['subject_type', 'subject_id']);
            $table->index(['company_id', 'created_at']);
            $table->index('operation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_client_writes');
    }
};
