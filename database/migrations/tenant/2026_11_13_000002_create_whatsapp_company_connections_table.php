<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The MCP connection a WhatsApp conversation uses for each company: tokens are pinned to one
 * company, so switching company switches connection. Created the first time a company is used.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_company_connections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('whatsapp_conversation_id')->constrained('whatsapp_conversations')->cascadeOnDelete();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('mcp_connection_id')->unique()->constrained('mcp_connections')->cascadeOnDelete();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique(['whatsapp_conversation_id', 'company_id'], 'whatsapp_company_connections_pair_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_company_connections');
    }
};
