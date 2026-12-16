<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Why a batch, and each of its females, is in a service order: chosen by the user, or left with the
 * bulls without planning it. Also what the user said about heifers that had another destination,
 * kept on the row because a planned order applies it on the day it starts.
 *
 * Plain columns only: adding a foreign key would rebuild the table on SQLite and could lose the
 * condition of uq_sob_one_running_per_batch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_order_batches', function (Blueprint $table) {
            $table->string('entry_kind', 20)->default('CHOSEN')->after('joined_after_start'); // ServiceEntryKind
            $table->string('heifer_destination', 20)->nullable()->after('entry_kind');        // HeiferDestination; null = never asked
        });

        Schema::table('service_order_females', function (Blueprint $table) {
            $table->string('entry_kind', 20)->default('CHOSEN')->after('joined_after_start'); // ServiceEntryKind
        });

        // A crossing registered as a service was never planned: its batches and females say so.
        $crossings = DB::table('service_orders')->where('is_unplanned', true)->pluck('id');
        foreach ($crossings->chunk(500) as $ids) {
            DB::table('service_order_batches')->whereIn('service_order_id', $ids)->update(['entry_kind' => 'UNPLANNED']);
            DB::table('service_order_females')->whereIn('service_order_id', $ids)->update(['entry_kind' => 'UNPLANNED']);
        }
    }

    public function down(): void
    {
        Schema::table('service_order_females', function (Blueprint $table) {
            $table->dropColumn('entry_kind');
        });

        Schema::table('service_order_batches', function (Blueprint $table) {
            $table->dropColumn(['entry_kind', 'heifer_destination']);
        });
    }
};
