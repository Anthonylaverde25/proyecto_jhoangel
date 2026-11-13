<?php

declare(strict_types=1);

use App\Infrastructure\Access\AccessCatalogSynchronizer;
use Illuminate\Database\Migrations\Migration;

/**
 * Adds the "Sanidad" module (health.evaluations, health.protocols, health.veterinarians,
 * health.portal) and grants it to OWNER and ADMIN. FOREMAN does not hold it.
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
