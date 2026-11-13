<?php

declare(strict_types=1);

use App\Infrastructure\Access\AccessCatalogSynchronizer;
use Illuminate\Database\Migrations\Migration;

/**
 * Adds "Configuración → Conexiones de IA" (settings.ai.manage) and grants it to OWNER and ADMIN.
 * FOREMAN does not hold it: issuing an MCP token, approving an OAuth request and using the
 * connections already issued all require it.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new AccessCatalogSynchronizer())->sync();
    }

    public function down(): void
    {
        // Removing a permission is an explicit decision, not a rollback side effect.
    }
};
