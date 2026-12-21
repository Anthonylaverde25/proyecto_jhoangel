<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The real breed composition of an animal, stored only when it differs from what its declared
 * breed implies (100 % of a pure breed, or 100 % "sin detalle" for Cruza).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('caravan_breed_shares', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('caravan_id')->constrained('caravans')->cascadeOnDelete();
            // NULL = "sin detalle": the part inherited from a crossbred animal of unknown make-up.
            $table->foreignId('breed_id')->nullable()->constrained('breeds')->restrictOnDelete();
            // Exact share over 65536 (2^16): 32768 = 50 %, 49152 = 75 %, 61440 = 93.75 %.
            $table->unsignedInteger('share');
            $table->timestamps();

            $table->unique(['caravan_id', 'breed_id'], 'uq_cbs_caravan_breed');
            $table->index('breed_id', 'idx_cbs_breed');
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE caravan_breed_shares ADD CONSTRAINT chk_cbs_share CHECK (share BETWEEN 1 AND 65536)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('caravan_breed_shares');
    }
};
