<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * From what share of a single breed a calf is proposed as that breed instead of Cruza, as each
 * company works it. Stored over 65536 like the breed shares: 61440 = 93.75 % (15/16).
 * Configuración → Hacienda → Razas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->unsignedInteger('breed_purity_threshold')->default(61440)
                ->comment('Share over 65536 from which a single breed is proposed as pure');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('breed_purity_threshold');
        });
    }
};
