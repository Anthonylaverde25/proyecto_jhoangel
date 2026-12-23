<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kinds of land inside each paddock (upland, midslope, lowlands). It describes the terrain, so it
 * has no history: it only changes with drainage works or to correct it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paddock_environments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('paddock_id');
            $table->string('environment', 20);                 // PaddockEnvironment
            $table->decimal('area_ha', 10, 2)->nullable();      // null = present, hectares unknown
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign(['paddock_id', 'company_id'], 'fk_penv_paddock_company')
                ->references(['id', 'company_id'])->on('paddocks')->cascadeOnDelete();

            $table->unique(['paddock_id', 'environment'], 'uq_penv_paddock_environment');
            $table->index(['company_id', 'environment'], 'idx_penv_company_environment');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paddock_environments');
    }
};
