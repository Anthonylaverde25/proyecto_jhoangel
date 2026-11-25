<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where the animals of an ING-03 go, frozen when it is issued (RULE, BY_ANIMAL, IDENTIFY),
        // and the lot codes printed on it ([{code: "L1", batch_id, name, head_count}]): the scan
        // reads "L1" against what the paper said, even if the head moved since.
        Schema::table('entry_order_receipt_sheets', function (Blueprint $table) {
            $table->string('destination_mode', 20)->default('RULE')->after('reference_mode');
            $table->json('lot_legend')->nullable()->after('destination_mode');
        });
    }

    public function down(): void
    {
        Schema::table('entry_order_receipt_sheets', function (Blueprint $table) {
            $table->dropColumn(['destination_mode', 'lot_legend']);
        });
    }
};
