<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The served batch a female was in when she was exposed: the tacto groups and rates by it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_order_females', function (Blueprint $table) {
            $table->unsignedBigInteger('exposed_batch_id')->nullable()->after('female_caravan_id');
            $table->foreign(['exposed_batch_id', 'company_id'], 'fk_sof_exposed_batch')
                ->references(['id', 'company_id'])->on('batches')->restrictOnDelete();
            $table->index(['service_order_id', 'exposed_batch_id'], 'idx_sof_order_batch');
        });
    }

    public function down(): void
    {
        Schema::table('service_order_females', function (Blueprint $table) {
            // SQLite drops a foreign key by its columns only; MySQL by the name given in up().
            $table->dropForeign(DB::getDriverName() === 'sqlite' ? ['exposed_batch_id', 'company_id'] : 'fk_sof_exposed_batch');
            $table->dropIndex('idx_sof_order_batch');
            $table->dropColumn('exposed_batch_id');
        });
    }
};
