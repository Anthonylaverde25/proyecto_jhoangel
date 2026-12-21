<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Drawn outlines of paddocks and pens, one immutable row per version (MP1). Redrawing closes the
 * current version and adds a new one; removing an outline closes it without a successor.
 * The declared surface stays in paddocks.area_ha: these are the measured hectares.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paddock_boundaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('paddock_id');

            // Equals paddock_id while this version is the current one, NULL once superseded.
            // The unique index keeps a single current outline per paddock (MySQL has no partial indexes).
            $table->unsignedBigInteger('current_paddock_id')->nullable();

            // GeoJSON Polygon (RFC 7946): WGS84, [lng, lat], 6 decimals, one exterior ring (MP3).
            $table->json('geometry');

            // Derived from geometry by the backend when the version is created. Rows are immutable,
            // so these snapshots can never drift from the polygon they describe.
            $table->decimal('area_ha', 12, 4);
            $table->decimal('centroid_lng', 9, 6);
            $table->decimal('centroid_lat', 9, 6);
            $table->decimal('min_lng', 9, 6);
            $table->decimal('min_lat', 9, 6);
            $table->decimal('max_lng', 9, 6);
            $table->decimal('max_lat', 9, 6);

            $table->string('source', 20); // PaddockBoundarySource: DRAWN | IMPORTED
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('superseded_at')->nullable();

            $table->foreign(['paddock_id', 'company_id'], 'fk_paddock_boundaries_paddock_company')
                ->references(['id', 'company_id'])->on('paddocks')
                ->cascadeOnDelete();

            $table->unique('current_paddock_id', 'uq_paddock_boundaries_current');
            $table->index(['company_id', 'current_paddock_id'], 'idx_paddock_boundaries_company_current');
            $table->index(['paddock_id', 'created_at'], 'idx_paddock_boundaries_history');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE paddock_boundaries ADD CONSTRAINT chk_paddock_boundaries_current
                CHECK (current_paddock_id IS NULL OR current_paddock_id = paddock_id)');
            DB::statement('ALTER TABLE paddock_boundaries ADD CONSTRAINT chk_paddock_boundaries_superseded
                CHECK ((current_paddock_id IS NULL) = (superseded_at IS NOT NULL))');
            DB::statement('ALTER TABLE paddock_boundaries ADD CONSTRAINT chk_paddock_boundaries_area
                CHECK (area_ha > 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('paddock_boundaries');
    }
};
