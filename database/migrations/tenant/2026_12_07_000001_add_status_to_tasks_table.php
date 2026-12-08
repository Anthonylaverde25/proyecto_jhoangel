<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lifecycle status of a task: pending (default) or completed, with completion timestamp.
 * Existing rows default to pending.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->string('status', 20)->default('pending')->after('urgency'); // pending | completed
            $table->timestamp('completed_at')->nullable()->after('scheduled_for');

            $table->index(['company_id', 'status'], 'tasks_company_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropIndex('tasks_company_status_idx');
            $table->dropColumn(['status', 'completed_at']);
        });
    }
};
