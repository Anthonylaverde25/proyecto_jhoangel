<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tracks when and to which employee a task was last communicated via WhatsApp.
 * Composite FK guarantees the notified employee belongs to the task's company.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->unsignedBigInteger('notified_employee_id')->nullable()->after('completed_at');
            $table->timestamp('notified_at')->nullable()->after('notified_employee_id');

            $table->index(['company_id', 'notified_employee_id'], 'tasks_company_notified_emp_idx');
            $table->foreign(['notified_employee_id', 'company_id'], 'tasks_notified_emp_company_fk')
                ->references(['id', 'company_id'])
                ->on('employees')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropForeign('tasks_notified_emp_company_fk');
            $table->dropIndex('tasks_company_notified_emp_idx');
        });

        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropColumn(['notified_employee_id', 'notified_at']);
        });
    }
};
