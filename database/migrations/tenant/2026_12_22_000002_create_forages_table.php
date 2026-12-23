<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Forages a company can declare in its paddocks. Each company owns its list: it starts with the base
 * one and may add, correct or switch off its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('code', 40)->nullable();             // ALFALFA; null when the company added it
            $table->string('name', 80);                         // Spanish display name
            $table->string('scientific_name', 120)->nullable();
            $table->string('family', 16);                       // ForageFamily: GRASS | LEGUME | OTHER
            $table->string('life_cycle', 16);                   // ForageLifeCycle: ANNUAL | PERENNIAL
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'name'], 'uq_forages_company_name');
            $table->unique(['company_id', 'code'], 'uq_forages_company_code'); // NULL codes never collide
            $table->unique(['id', 'company_id'], 'uq_forages_id_company');     // target of company-scoped FKs
            $table->index(['company_id', 'is_active'], 'idx_forages_company_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forages');
    }
};
