<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The paddock a planned service was meant for (P8). Only an intention: the real place is
 * service_order_locations once the bulls go out; starting the order compares both.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('planned_paddock_id')->nullable()->after('batch_id');
            // SQLite adds a foreign key by rebuilding the table, which turns the partial
            // uq_so_one_active_per_batch into a plain unique index: there the column goes alone.
            if (DB::getDriverName() !== 'sqlite') {
                $table->foreign(['planned_paddock_id', 'company_id'], 'fk_so_planned_paddock')
                    ->references(['id', 'company_id'])->on('paddocks')->restrictOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('service_orders', function (Blueprint $table) {
            if (DB::getDriverName() !== 'sqlite') {
                $table->dropForeign('fk_so_planned_paddock');
            }
            $table->dropColumn('planned_paddock_id');
        });
    }
};
