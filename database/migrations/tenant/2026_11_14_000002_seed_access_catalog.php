<?php

declare(strict_types=1);

use App\Infrastructure\Access\AccessCatalogSynchronizer;
use Illuminate\Database\Migrations\Migration;

/**
 * Loads the permission catalog and the system roles (Comercial + Hacienda). Runs as a migration,
 * not a seeder: a new tenant always migrates, and without roles nobody could sign in. A later
 * catalog change is a new migration that calls the same idempotent synchronizer.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new AccessCatalogSynchronizer())->sync();
    }

    public function down(): void
    {
        // The tables themselves are dropped by 2026_11_14_000001.
    }
};
