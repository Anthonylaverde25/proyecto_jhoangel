<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The step of pregnant females from Recría to Cría: to another batch (with its registered transfer)
 * or the whole batch, which changes activity without moving anybody. A WHOLE_BATCH step is also the
 * activity history of the batch: before it, the batch was in from_activity_id.
 */
return new class extends Migration
{
    private const MOVEMENTS_BEFORE = ['ORIGIN', 'ENTRY', 'EXIT', 'TRANSFER', 'WEANING', 'PURCHASE', 'DEATH', 'SALE', 'SALE_VOID'];
    private const MOVEMENTS_AFTER = [...self::MOVEMENTS_BEFORE, 'TRANSFER_VOID'];

    public function up(): void
    {
        Schema::create('breeding_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('kind', 20);                          // BreedingStepKind: EXISTING_BATCH | NEW_BATCH | WHOLE_BATCH
            $table->unsignedBigInteger('source_batch_id');
            $table->unsignedBigInteger('target_batch_id');       // the same batch in WHOLE_BATCH
            $table->date('stepped_on');

            // What the batch was before the step; only WHOLE_BATCH changes the batch itself.
            $table->foreignId('from_activity_id')->constrained('activities')->restrictOnDelete();
            $table->foreignId('to_activity_id')->constrained('activities')->restrictOnDelete();
            $table->foreignId('from_batch_type_id')->nullable()->constrained('batch_types')->restrictOnDelete();

            // Last movement of the company when the step was recorded: it orders what happened the same day (P6).
            $table->unsignedBigInteger('last_movement_id')->nullable();

            // The closing it was answered in (null: from the batch) and the transfer it registered.
            $table->foreignId('service_order_id')->nullable()->constrained('service_orders')->nullOnDelete();
            $table->foreignId('transfer_order_id')->nullable()->constrained('transfer_orders')->nullOnDelete();

            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->foreign(['source_batch_id', 'company_id'], 'fk_breeding_steps_source')
                ->references(['id', 'company_id'])->on('batches')->cascadeOnDelete();
            $table->foreign(['target_batch_id', 'company_id'], 'fk_breeding_steps_target')
                ->references(['id', 'company_id'])->on('batches')->cascadeOnDelete();

            $table->index(['source_batch_id', 'kind', 'stepped_on'], 'idx_breeding_steps_activity_at');
            $table->index(['company_id', 'stepped_on'], 'idx_breeding_steps_company_day');
        });

        Schema::create('breeding_step_animals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('breeding_step_id')->constrained('breeding_steps')->cascadeOnDelete();
            $table->foreignId('caravan_id')->constrained('caravans')->cascadeOnDelete();
            $table->boolean('was_pregnant');
            $table->foreignId('caravan_movement_id')->nullable()->constrained('caravan_movements')->nullOnDelete(); // null in WHOLE_BATCH

            // Filled only when the step made her replacement (D13): what it goes back to if undone.
            $table->boolean('became_replacement')->default(false);
            $table->foreignId('from_category_id')->nullable()->constrained('animal_categories')->nullOnDelete();
            $table->foreignId('from_subcategory_id')->nullable()->constrained('animal_subcategories')->nullOnDelete();
            $table->timestamps();

            $table->unique(['breeding_step_id', 'caravan_id'], 'uq_breeding_step_animal');
            $table->index(['caravan_id'], 'idx_breeding_step_animals_caravan');
        });

        // «No pasan: son para venta»: said of this pregnancy, gone with it. Plain columns, so SQLite
        // does not rebuild the table.
        Schema::table('caravan_gestations', function (Blueprint $table) {
            $table->timestamp('kept_for_sale_at')->nullable();
            $table->unsignedBigInteger('kept_for_sale_by_user_id')->nullable();
        });

        Schema::table('caravan_movements', function (Blueprint $table) {
            $table->enum('type', self::MOVEMENTS_AFTER)->default('ENTRY')->change();
        });
    }

    public function down(): void
    {
        if (DB::table('caravan_movements')->where('type', 'TRANSFER_VOID')->exists()) {
            throw new RuntimeException('Cannot roll back: there are TRANSFER_VOID movements. Remove the undone steps first.');
        }
        if (DB::table('breeding_steps')->where('kind', 'WHOLE_BATCH')->whereNull('voided_at')->exists()) {
            throw new RuntimeException('Cannot roll back: there are batches that changed activity. Undo those steps first.');
        }

        Schema::table('caravan_movements', function (Blueprint $table) {
            $table->enum('type', self::MOVEMENTS_BEFORE)->default('ENTRY')->change();
        });
        Schema::table('caravan_gestations', function (Blueprint $table) {
            $table->dropColumn(['kept_for_sale_at', 'kept_for_sale_by_user_id']);
        });
        Schema::dropIfExists('breeding_step_animals');
        Schema::dropIfExists('breeding_steps');
    }
};
