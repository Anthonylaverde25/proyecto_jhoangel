<?php

declare(strict_types=1);

use App\Infrastructure\Access\AccessCatalogSynchronizer;
use Illuminate\Database\Migrations\Migration;

/**
 * Adds the "Empresa → Usuarios y permisos" submodule (company.users.manage) and grants it to OWNER
 * and ADMIN. Renamed to settings.users.manage by 2026_11_14_000006. The synchronizer is idempotent and never removes anything.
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
