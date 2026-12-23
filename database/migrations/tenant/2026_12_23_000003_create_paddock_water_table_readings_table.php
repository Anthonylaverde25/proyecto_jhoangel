<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How deep the water table (napa) of a paddock was, one row per day it was measured. Whether it rose
 * or fell is read from these rows, never stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paddock_water_table_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('paddock_id');
            $table->date('measured_on');
            $table->decimal('depth_m', 5, 2);                   // metres from the ground down to the water; 0 = at the surface
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign(['paddock_id', 'company_id'], 'fk_pwt_paddock_company')
                ->references(['id', 'company_id'])->on('paddocks')->restrictOnDelete();

            $table->unique(['paddock_id', 'measured_on'], 'uq_pwt_paddock_day');
            $table->index(['company_id', 'paddock_id', 'measured_on'], 'idx_pwt_paddock_timeline');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paddock_water_table_readings');
    }
};
