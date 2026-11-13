<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A task may be scheduled for an employee of the same company (the composite foreign key keeps
 * both in one company) and for a day. Both optional. An employee with tasks cannot be deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->unsignedBigInteger('employee_id')->nullable()->after('urgency');
            $table->date('scheduled_for')->nullable()->after('employee_id');

            $table->index(['company_id', 'employee_id'], 'tasks_company_employee_idx');
            $table->index(['company_id', 'scheduled_for'], 'tasks_company_scheduled_idx');
            $table->foreign(['employee_id', 'company_id'], 'tasks_employee_company_fk')
                ->references(['id', 'company_id'])
                ->on('employees')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropForeign('tasks_employee_company_fk');
            $table->dropIndex('tasks_company_employee_idx');
            $table->dropIndex('tasks_company_scheduled_idx');
        });

        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropColumn(['employee_id', 'scheduled_for']);
        });
    }
};
