<?php

declare(strict_types=1);

use App\Infrastructure\Access\AccessCatalogSynchronizer;
use Illuminate\Database\Migrations\Migration;

/**
 * Adds "Configuración → Registros de IA" (settings.ai_activity.view): what the AI channels recorded
 * in the company. OWNER and ADMIN hold it through settings.*; FOREMAN does not.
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
