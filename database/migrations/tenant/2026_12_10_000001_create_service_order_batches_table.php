<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The batches a service order serves, with dates (P17). A natural service serves every batch that
 * shares the bulls' place; a batch that leaves and comes back gets a new row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_order_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('service_order_id')->constrained('service_orders')->cascadeOnDelete();
            $table->unsignedBigInteger('batch_id');
            $table->date('served_from')->nullable();           // null while the order is only planned
            $table->date('served_until')->nullable();          // null = still served
            $table->boolean('joined_after_start')->default(false); // P6: entered the place after the start
            $table->string('exit_reason', 30)->nullable();     // ServiceExposureExitReason
            $table->timestamps();

            $table->foreign(['batch_id', 'company_id'])
                ->references(['id', 'company_id'])->on('batches')->restrictOnDelete(); // history outlives the batch

            $table->index(['service_order_id', 'served_until'], 'idx_sob_order_open');
            $table->index(['batch_id', 'served_until'], 'idx_sob_batch_open');
        });

        $this->createOneRunningOrderPerBatchGuard();
    }

    public function down(): void
    {
        Schema::dropIfExists('service_order_batches');
    }

    /** A batch is served by one running order at a time. Planned rows (served_from null) are left to the policy. */
    private function createOneRunningOrderPerBatchGuard(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('CREATE UNIQUE INDEX uq_sob_one_running_per_batch ON service_order_batches (batch_id) WHERE served_from IS NOT NULL AND served_until IS NULL');

            return;
        }

        DB::statement('CREATE UNIQUE INDEX uq_sob_one_running_per_batch ON service_order_batches ((IF(served_from IS NOT NULL AND served_until IS NULL, batch_id, NULL)))');
    }
};
