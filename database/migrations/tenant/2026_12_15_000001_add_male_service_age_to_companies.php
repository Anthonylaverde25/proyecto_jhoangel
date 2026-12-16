<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * From what age a male that is not castrated can serve, as each company works it (breed, feeding
 * and management change it), and how long before that age it is warned about when he lives with
 * females. Configuración → Hacienda.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->unsignedTinyInteger('male_service_age_months')->default(10)
                ->comment('Age from which an entire male can serve');
            $table->unsignedTinyInteger('male_service_warning_months')->default(1)
                ->comment('Months before that age he is warned about beside females');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['male_service_age_months', 'male_service_warning_months']);
        });
    }
};
