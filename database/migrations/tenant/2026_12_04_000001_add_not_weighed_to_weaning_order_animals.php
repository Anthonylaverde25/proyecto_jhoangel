<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The weaning weight is the main figure of a cow-calf operation: a calf is weaned with its weight
 * or with the declaration that it was not weighed. The weight itself lives in caravan_weights; the
 * line keeps only the declaration, so a missing weight is always explained.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('weaning_order_animals', function (Blueprint $table) {
            $table->boolean('not_weighed')->default(false)->after('caravan_movement_id');
        });
    }

    public function down(): void
    {
        Schema::table('weaning_order_animals', function (Blueprint $table) {
            $table->dropColumn('not_weighed');
        });
    }
};
