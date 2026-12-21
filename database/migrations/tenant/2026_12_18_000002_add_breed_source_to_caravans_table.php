<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('caravans', function (Blueprint $table): void {
            // declared: loaded with the animal (purchase, initial herd).
            // calculated: derived from the parents at birth or on a recalculation.
            // manual: chosen by the operator over the proposal; a recalculation never changes it.
            $table->enum('breed_source', ['declared', 'calculated', 'manual'])
                ->default('declared')
                ->after('breed_id');
        });
    }

    public function down(): void
    {
        Schema::table('caravans', function (Blueprint $table): void {
            $table->dropColumn('breed_source');
        });
    }
};
