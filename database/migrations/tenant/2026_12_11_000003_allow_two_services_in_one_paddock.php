<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two natural services may share a paddock (a juntada): each order keeps its batches and bulls, and
 * the females of both meet the bulls of both while they are together. The guard of one running
 * service per paddock goes; the one of a single current place per order stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS uq_sol_one_order_per_paddock');

            return;
        }

        DB::statement('DROP INDEX uq_sol_one_order_per_paddock ON service_order_locations');
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('CREATE UNIQUE INDEX uq_sol_one_order_per_paddock ON service_order_locations (paddock_id) WHERE left_on IS NULL AND paddock_id IS NOT NULL');

            return;
        }

        DB::statement('CREATE UNIQUE INDEX uq_sol_one_order_per_paddock ON service_order_locations ((IF(left_on IS NULL, paddock_id, NULL)))');
    }
};
