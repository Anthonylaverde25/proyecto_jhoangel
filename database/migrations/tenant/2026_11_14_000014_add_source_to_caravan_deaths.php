<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who recorded each death (App\Core\Enums\DeathSource): the web system or an AI client (assistant,
 * MCP, WhatsApp), so a death recorded by AI can always be told apart. Existing rows were manual.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('caravan_deaths', function (Blueprint $table): void {
            $table->string('source', 20)->default('MANUAL')->after('registered_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('caravan_deaths', function (Blueprint $table): void {
            $table->dropColumn('source');
        });
    }
};
