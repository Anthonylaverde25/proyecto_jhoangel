<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a closed gestation says about the calf it carried, so a cow that lost it can be told apart
 * from one that failed her service:
 *  - `loss_gestation_months`: months of pregnancy when it was lost (deduced from its due date, or
 *    declared when nothing to deduce from). A late abortion leaves the cow with milk.
 *  - `calf_died_at_foot`: a full-term calving whose calf was born alive and died at foot (M on the
 *    PAR-01). The gestation closes successful; the cow is left without her calf.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('caravan_gestations', function (Blueprint $table) {
            $table->decimal('loss_gestation_months', 3, 1)->nullable()->after('loss_notes');
            $table->boolean('calf_died_at_foot')->default(false)->after('loss_gestation_months');
        });

        // Calvings already registered with M on a birth order.
        $gestationIds = DB::table('birth_order_animals')
            ->where('outcome', 'PERINATAL_DEATH')
            ->whereNotNull('gestation_id')
            ->pluck('gestation_id');

        if ($gestationIds->isNotEmpty()) {
            DB::table('caravan_gestations')->whereIn('id', $gestationIds)->update(['calf_died_at_foot' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('caravan_gestations', function (Blueprint $table) {
            $table->dropColumn(['loss_gestation_months', 'calf_died_at_foot']);
        });
    }
};
