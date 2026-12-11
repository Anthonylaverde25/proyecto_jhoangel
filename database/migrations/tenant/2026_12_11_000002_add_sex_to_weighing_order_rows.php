<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A row of a group weighing may cover one sex of a category of both sexes (Ternero · machos /
 * hembras). Null keeps meaning the whole category.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('weighing_order_category_averages', function (Blueprint $table): void {
            $table->char('sex', 1)->nullable()->after('category_id');
        });

        // The new unique first: the old one backs the weighing_order_id foreign key on MySQL.
        Schema::table('weighing_order_category_averages', function (Blueprint $table): void {
            $table->unique(['weighing_order_id', 'batch_id', 'category_id', 'sex'], 'wo_category_averages_order_batch_category_sex_unique');
        });
        Schema::table('weighing_order_category_averages', function (Blueprint $table): void {
            $table->dropUnique('wo_category_averages_order_batch_category_unique');
        });

        Schema::table('weighing_order_groups', function (Blueprint $table): void {
            $table->char('sex', 1)->nullable()->after('category_id');
        });
    }

    public function down(): void
    {
        Schema::table('weighing_order_groups', function (Blueprint $table): void {
            $table->dropColumn('sex');
        });

        Schema::table('weighing_order_category_averages', function (Blueprint $table): void {
            $table->unique(['weighing_order_id', 'batch_id', 'category_id'], 'wo_category_averages_order_batch_category_unique');
        });
        Schema::table('weighing_order_category_averages', function (Blueprint $table): void {
            $table->dropUnique('wo_category_averages_order_batch_category_sex_unique');
            $table->dropColumn('sex');
        });
    }
};
