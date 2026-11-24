<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A destination may also name a breed of its category line: "heifers, Angus → batch A; heifers,
 * Hereford → batch B". Null keeps the rule for every breed of the line, as before. A received
 * caravan goes to the rule of its line, breed and sex, else of its line and breed, else of its
 * line and sex, else of its whole line, else to the transit batch.
 *
 * The new unique index is created before the old one is dropped: it starts with the category
 * line, so the line's foreign key always has an index to rest on. Two rules without breed are
 * still told apart by the domain (a unique index does not compare NULLs).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entry_order_destinations', function (Blueprint $table) {
            $table->foreignId('entry_order_breed_id')->nullable()->after('entry_order_category_id')
                ->constrained('entry_order_breeds')->cascadeOnDelete();
            $table->unique(['entry_order_category_id', 'entry_order_breed_id', 'sex_scope'], 'eod_line_breed_sex_unique');
        });

        Schema::table('entry_order_destinations', function (Blueprint $table) {
            $table->dropUnique('eod_line_sex_unique');
        });
    }

    public function down(): void
    {
        // Rules by breed cannot be told apart without their breed: they are dropped.
        DB::table('entry_order_destinations')->whereNotNull('entry_order_breed_id')->delete();

        Schema::table('entry_order_destinations', function (Blueprint $table) {
            $table->unique(['entry_order_category_id', 'sex_scope'], 'eod_line_sex_unique');
        });

        Schema::table('entry_order_destinations', function (Blueprint $table) {
            $table->dropUnique('eod_line_breed_sex_unique');
            $table->dropConstrainedForeignId('entry_order_breed_id');
        });
    }
};
