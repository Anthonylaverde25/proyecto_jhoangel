<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A physical place of a company where batches stay: a pasture paddock or a pen (P10).
 * Archived with is_active, never deleted while it has stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paddocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('code', 32)->nullable();            // P-04, C-01
            $table->decimal('area_ha', 10, 2)->nullable();     // null = "sin superficie"
            $table->string('kind', 20);                        // PaddockKind: PASTURE | PEN
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'name'], 'uq_paddocks_company_name');
            $table->unique(['company_id', 'code'], 'uq_paddocks_company_code'); // NULL codes never collide
            $table->unique(['id', 'company_id'], 'uq_paddocks_id_company');     // target of company-scoped FKs
            $table->index(['company_id', 'is_active'], 'idx_paddocks_company_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paddocks');
    }
};
