<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How salty the water table (napa) of a paddock was, one row per day a sample was drawn. It is apart
 * from its depth because it is measured far less often, and on days of its own. The range each value
 * falls in is read from it (WaterTableSalinityLevel), never stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paddock_water_table_salinities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('paddock_id');
            $table->date('sampled_on');                         // the day the water was drawn, not the laboratory's
            $table->decimal('salinity_ds_m', 5, 2);             // electrical conductivity, dS/m
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign(['paddock_id', 'company_id'], 'fk_pws_paddock_company')
                ->references(['id', 'company_id'])->on('paddocks')->restrictOnDelete();

            $table->unique(['paddock_id', 'sampled_on'], 'uq_pws_paddock_day');
            $table->index(['company_id', 'paddock_id', 'sampled_on'], 'idx_pws_paddock_timeline');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paddock_water_table_salinities');
    }
};
