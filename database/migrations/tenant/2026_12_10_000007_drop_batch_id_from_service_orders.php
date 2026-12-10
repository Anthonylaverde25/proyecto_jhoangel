<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A service order no longer belongs to one batch: its batches live in service_order_batches (P17).
 * The old guard (one DRAFT/APPROVED order per batch) is replaced by uq_sob_one_running_per_batch
 * and ServiceStartPolicy. Development keeps no compatibility: test data is re-seeded after this.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->dropOneActivePerBatchGuard();

        if (DB::getDriverName() === 'sqlite') {
            // SQLite rebuilds the table to drop the key: the indexes over the column go first.
            DB::statement('DROP INDEX IF EXISTS idx_so_batch_status');
            Schema::table('service_orders', function (Blueprint $table) {
                $table->dropForeign(['batch_id']);
            });
        } else {
            Schema::table('service_orders', function (Blueprint $table) {
                $table->dropForeign(['batch_id']);
                $table->dropIndex('idx_so_batch_status');
            });
        }

        Schema::table('service_orders', function (Blueprint $table) {
            $table->dropColumn('batch_id');
        });
    }

    public function down(): void
    {
        Schema::table('service_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('batch_id')->nullable()->after('company_id');
            $table->foreign('batch_id')->references('id')->on('batches')->onDelete('restrict');
            $table->index(['company_id', 'batch_id', 'status'], 'idx_so_batch_status');
        });

        DB::table('service_orders')->update([
            'batch_id' => DB::raw('(SELECT MIN(sob.batch_id) FROM service_order_batches sob WHERE sob.service_order_id = service_orders.id)'),
        ]);

        $this->createOneActivePerBatchGuard();
    }

    private function dropOneActivePerBatchGuard(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS uq_so_one_active_per_batch');

            return;
        }

        Schema::table('service_orders', function (Blueprint $table) {
            $table->dropUnique('uq_so_one_active_per_batch');
            $table->dropColumn('active_batch_guard');
        });
    }

    private function createOneActivePerBatchGuard(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE UNIQUE INDEX uq_so_one_active_per_batch ON service_orders (batch_id) WHERE status IN ('DRAFT', 'APPROVED')");

            return;
        }

        Schema::table('service_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('active_batch_guard')
                ->nullable()
                ->storedAs("CASE WHEN status IN ('DRAFT', 'APPROVED') THEN batch_id END");
            $table->unique('active_batch_guard', 'uq_so_one_active_per_batch');
        });
    }
};
