<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an entry order did differently from its plan: caravans of a reception that entered another
 * batch than the distribution in force said (DESTINATION), or the distribution itself changed after
 * the purchase was confirmed (PLAN). Internal, never blocking, and reviewed by whoever planned —
 * unlike an incident, which is settled with the seller.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entry_order_deviations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('entry_order_id')->constrained('entry_orders')->cascadeOnDelete();
            $table->foreignId('entry_order_dte_id')->nullable()->constrained('entry_order_dtes')->nullOnDelete();
            $table->string('kind', 20);
            // What the plan said and what was done, in words ("Rodeo Cría Norte"), and their batches.
            $table->string('planned', 500)->nullable();
            $table->string('actual', 500)->nullable();
            $table->foreignId('planned_batch_id')->nullable()->constrained('batches')->nullOnDelete();
            $table->foreignId('actual_batch_id')->nullable()->constrained('batches')->nullOnDelete();
            $table->unsignedInteger('head_count')->default(0);
            // Caravans, rules before and after: the facts behind the words.
            $table->json('metadata')->nullable();
            $table->string('reason', 255)->nullable();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();

            $table->index(['company_id', 'entry_order_id'], 'eodev_order_idx');
            $table->index(['company_id', 'reviewed_at'], 'eodev_review_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entry_order_deviations');
    }
};
