<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Days the producer wants each paddock to rest: it depends on its pasture and the season, so it is
 * declared per paddock. Null = not declared, the default applies (PaddockEntity::DEFAULT_REST_TARGET_DAYS).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paddocks', function (Blueprint $table) {
            $table->unsignedSmallInteger('rest_target_days')->nullable()->after('area_ha');
        });
    }

    public function down(): void
    {
        Schema::table('paddocks', function (Blueprint $table) {
            $table->dropColumn('rest_target_days');
        });
    }
};
