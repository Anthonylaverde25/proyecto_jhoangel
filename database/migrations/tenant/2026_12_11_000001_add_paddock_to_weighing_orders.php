<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A paddock is weighed in one pass: every batch grazing it goes through the chute together, so
     * one order keeps that pass. The weight still belongs to each batch and its caravans, which is
     * why every average and every cage says which batch it is for. A cage with no batch carried
     * one category of several batches weighed together. The paddock only names the pass.
     */
    public function up(): void
    {
        Schema::table('weighing_orders', function (Blueprint $table) {
            $table->foreignId('paddock_id')->nullable()->after('batch_id')
                ->constrained('paddocks')->restrictOnDelete();
        });

        Schema::table('weighing_order_category_averages', function (Blueprint $table) {
            $table->foreignId('batch_id')->nullable()->after('weighing_order_id')
                ->constrained('batches')->restrictOnDelete();
            // Several batches of this category went through as one group and share its average.
            $table->boolean('weighed_together')->default(false)->after('average_weight');
        });

        // The new unique index goes in first: the old one backs the foreign key of the order.
        Schema::table('weighing_order_category_averages', function (Blueprint $table) {
            $table->unique(['weighing_order_id', 'batch_id', 'category_id'], 'wo_category_averages_order_batch_category_unique');
        });
        Schema::table('weighing_order_category_averages', function (Blueprint $table) {
            $table->dropUnique('wo_category_averages_order_category_unique');
        });

        Schema::table('weighing_order_groups', function (Blueprint $table) {
            $table->foreignId('batch_id')->nullable()->after('weighing_order_id')
                ->constrained('batches')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('weighing_order_groups', function (Blueprint $table) {
            $table->dropConstrainedForeignId('batch_id');
        });

        Schema::table('weighing_order_category_averages', function (Blueprint $table) {
            $table->unique(['weighing_order_id', 'category_id'], 'wo_category_averages_order_category_unique');
        });
        Schema::table('weighing_order_category_averages', function (Blueprint $table) {
            $table->dropUnique('wo_category_averages_order_batch_category_unique');
            $table->dropColumn('weighed_together');
            $table->dropConstrainedForeignId('batch_id');
        });

        Schema::table('weighing_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('paddock_id');
        });
    }
};
