<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Potreros 2.6 (P13/P16): an unplanned crossing is seen before any order exists.
 *
 * - service_orders.is_unplanned: a registered order the user created from an unplanned crossing
 *   (or to explain a conception outside its service). The kind stays REGISTERED.
 * - service_order_incidents: the order becomes optional and the paddock is recorded, so the
 *   crossing is raised where it happened and is attached to the order once it is registered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_orders', function (Blueprint $table) {
            $table->boolean('is_unplanned')->default(false)->after('kind');
        });

        Schema::table('service_order_incidents', function (Blueprint $table) {
            $table->unsignedBigInteger('service_order_id')->nullable()->change();
            $table->unsignedBigInteger('paddock_id')->nullable()->after('service_order_id');
            $table->index(['company_id', 'paddock_id', 'status'], 'idx_soi_paddock_status');
            if (DB::getDriverName() !== 'sqlite') {
                $table->foreign(['paddock_id', 'company_id'], 'fk_soi_paddock')
                    ->references(['id', 'company_id'])->on('paddocks')->restrictOnDelete();
            }
        });
    }

    public function down(): void
    {
        DB::table('service_order_incidents')->whereNull('service_order_id')->delete();

        Schema::table('service_order_incidents', function (Blueprint $table) {
            if (DB::getDriverName() !== 'sqlite') {
                $table->dropForeign('fk_soi_paddock');
            }
            $table->dropIndex('idx_soi_paddock_status');
            $table->dropColumn('paddock_id');
            $table->unsignedBigInteger('service_order_id')->nullable(false)->change();
        });

        Schema::table('service_orders', function (Blueprint $table) {
            $table->dropColumn('is_unplanned');
        });
    }
};
