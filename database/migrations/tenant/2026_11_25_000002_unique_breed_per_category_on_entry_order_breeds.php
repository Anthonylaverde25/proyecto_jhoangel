<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The same breed and coat may be declared for two categories of a purchase (30 Terneros and 20
 * Vaquillonas, all Angus Negro), never twice for the same one — as EntryTroop already rules. The
 * unique index predates the breed lines by category (2026_11_19) and refused such a purchase.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entry_order_breeds', function (Blueprint $table): void {
            $table->dropUnique(['entry_order_id', 'breed_id', 'color_id']);
            $table->unique(['entry_order_id', 'category_position', 'breed_id', 'color_id'], 'entry_order_breeds_line_breed_color_unique');
        });
    }

    /**
     * Back to one line per breed and coat in the whole order: fails while some order declares the
     * same breed and coat for two categories.
     */
    public function down(): void
    {
        Schema::table('entry_order_breeds', function (Blueprint $table): void {
            $table->dropUnique('entry_order_breeds_line_breed_color_unique');
            $table->unique(['entry_order_id', 'breed_id', 'color_id']);
        });
    }
};
