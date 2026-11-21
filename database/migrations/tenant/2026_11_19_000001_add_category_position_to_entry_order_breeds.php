<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The category line a breed of the purchase belongs to ("Angus Negro, the heifers"): null
        // for a breed of the whole troop, as every breed was before.
        Schema::table('entry_order_breeds', function (Blueprint $table) {
            $table->unsignedTinyInteger('category_position')->nullable()->after('position');
        });
    }

    public function down(): void
    {
        Schema::table('entry_order_breeds', function (Blueprint $table) {
            $table->dropColumn('category_position');
        });
    }
};
