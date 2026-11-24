<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How many males and females of this breed, for a category of both sexes (Ternero) bought
        // with several breeds ("5 Angus: 2 machos y 3 hembras"). Optional, both or neither; the
        // other categories take their sex from the category.
        Schema::table('entry_order_breeds', function (Blueprint $table) {
            $table->unsignedInteger('male_count')->nullable()->after('head_count');
            $table->unsignedInteger('female_count')->nullable()->after('male_count');
        });
    }

    public function down(): void
    {
        Schema::table('entry_order_breeds', function (Blueprint $table) {
            $table->dropColumn(['male_count', 'female_count']);
        });
    }
};
