<?php

declare(strict_types=1);

use App\Infrastructure\Access\AccessCatalogSynchronizer;
use Illuminate\Database\Migrations\Migration;

/**
 * Adds the "Reproducción" module (breeding.services, breeding.diagnosis, breeding.births,
 * breeding.weaning). OWNER and ADMIN hold all of it; FOREMAN views and operates every stage
 * without voiding.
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
