<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('breeds', function (Blueprint $table): void {
            // True only for the generic crossbred breed ("Cruza", SENASA GC).
            $table->boolean('is_crossbred')->default(false)->after('name');
        });

        DB::table('breeds')->where('name', 'Cruza')->update(['is_crossbred' => true]);
    }

    public function down(): void
    {
        Schema::table('breeds', function (Blueprint $table): void {
            $table->dropColumn('is_crossbred');
        });
    }
};
