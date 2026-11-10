<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which animal categories each batch type is meant to receive: "Toritos de Reposición" takes
     * Torito, "Vientres de Reposición" takes Vaquillona / Reposición.
     *
     * A catalogue fact used to SUGGEST a destination batch (transfers between activities, sheets,
     * scanning). It never blocks a movement: an animal can still go to a batch of another type.
     */
    public function up(): void
    {
        if (Schema::hasTable('batch_type_categories')) {
            return;
        }

        Schema::create('batch_type_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_type_id')->constrained('batch_types')->cascadeOnDelete();
            $table->foreignId('animal_category_id')->constrained('animal_categories')->cascadeOnDelete();
            // Null = the category as a whole; set = only that subcategory (Vaquillona / Reposición).
            $table->foreignId('animal_subcategory_id')->nullable()->constrained('animal_subcategories')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['batch_type_id', 'animal_category_id', 'animal_subcategory_id'], 'batch_type_categories_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('batch_type_categories');
    }
};
