<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How many head of its category line are of this breed ("3 Angus, 2 Hereford" of 5
        // heifers). Optional: null when the purchase does not say it, as every breed was before.
        Schema::table('entry_order_breeds', function (Blueprint $table) {
            $table->unsignedInteger('head_count')->nullable()->after('category_position');
        });
    }

    public function down(): void
    {
        Schema::table('entry_order_breeds', function (Blueprint $table) {
            $table->dropColumn('head_count');
        });
    }
};
