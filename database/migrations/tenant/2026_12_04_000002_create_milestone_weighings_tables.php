<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The birth and the weaning weight of every calf, and how late they were taken.
 *
 * - milestone_weighing_windows: each company's scale per milestone, in days (no row = defaults).
 * - milestone_weighings: one row per calf and milestone, opened at the birth or the weaning. It is
 *   weighed then or stays pending ("se pesa después"); a weighing within the scale closes it and
 *   keeps the days elapsed and the stage it was taken at, so changing the scale never rewrites
 *   what was recorded. Past the scale it expires: the milestone weight is lost.
 * - milestone_weighing_incidents: problems with the weighing, declared by the operator (a broken
 *   scale) or raised when the scale runs out. Weighing later by itself raises nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('milestone_weighing_windows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('milestone', 10)->comment('BIRTH, WEANING');
            $table->unsignedSmallInteger('on_time_days');
            $table->unsignedSmallInteger('late_days');
            $table->unsignedSmallInteger('critical_days');
            $table->unsignedSmallInteger('last_warning_days');
            $table->timestamps();

            $table->unique(['company_id', 'milestone'], 'uq_mww_company_milestone');
        });

        Schema::create('milestone_weighing_incidents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('milestone', 10)->comment('BIRTH, WEANING');
            $table->foreignId('weaning_order_id')->nullable()->constrained('weaning_orders', 'id', 'fk_mwi_weaning_order')->nullOnDelete();
            $table->foreignId('birth_order_id')->nullable()->constrained('birth_orders', 'id', 'fk_mwi_birth_order')->nullOnDelete();

            $table->string('type', 24)->comment('SCALE_BROKEN, NO_SCALE, ANIMAL_NOT_WEIGHABLE, OTHER, EXPIRED');
            $table->text('detail');

            $table->string('status', 10)->default('OPEN')->comment('OPEN, RESOLVED');
            $table->text('resolution')->nullable();
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users', 'id', 'fk_mwi_resolved_by')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('raised_by_user_id')->nullable()->constrained('users', 'id', 'fk_mwi_raised_by')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'status'], 'idx_mwi_company_status');
        });

        Schema::create('milestone_weighings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('caravan_id')->constrained('caravans', 'id', 'fk_mw_caravan')->cascadeOnDelete();
            $table->string('milestone', 10)->comment('BIRTH, WEANING');
            $table->date('event_date')->comment('The birth or the weaning day: the scale counts from here');
            $table->foreignId('weaning_order_id')->nullable()->constrained('weaning_orders', 'id', 'fk_mw_weaning_order')->nullOnDelete();
            $table->foreignId('birth_order_id')->nullable()->constrained('birth_orders', 'id', 'fk_mw_birth_order')->nullOnDelete();

            $table->string('status', 10)->default('PENDING')->comment('PENDING, WEIGHED, EXPIRED');
            $table->foreignId('caravan_weight_id')->nullable()->constrained('caravan_weights', 'id', 'fk_mw_weight')->nullOnDelete();
            $table->date('weighed_on')->nullable();
            $table->unsignedSmallInteger('elapsed_days')->nullable()->comment('Days from the event to the weighing');
            $table->string('stage', 12)->nullable()->comment('Stage the weight was taken at, frozen then; EXPIRED when lost');
            $table->date('expired_on')->nullable();

            $table->foreignId('incident_id')->nullable()->constrained('milestone_weighing_incidents', 'id', 'fk_mw_incident')->nullOnDelete()
                ->comment('Problem declared at the event (broken scale...)');
            $table->foreignId('expiry_incident_id')->nullable()->constrained('milestone_weighing_incidents', 'id', 'fk_mw_expiry_incident')->nullOnDelete();
            $table->timestamps();

            $table->unique(['caravan_id', 'milestone'], 'uq_mw_caravan_milestone');
            $table->index(['company_id', 'status', 'milestone'], 'idx_mw_company_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('milestone_weighings');
        Schema::dropIfExists('milestone_weighing_incidents');
        Schema::dropIfExists('milestone_weighing_windows');
    }
};
