<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The write a WhatsApp confirmation stands for ({"tool", "arguments"}), kept with the button message
 * that asked for it: when the user taps Confirmar it is run exactly as stored, never rebuilt by the
 * model. Any other answer clears it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->json('pending_action')->nullable()->after('grounded');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropColumn('pending_action');
        });
    }
};
