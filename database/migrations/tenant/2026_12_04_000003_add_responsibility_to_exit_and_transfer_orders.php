<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Links exit and transfer orders to company staff: who each order is assigned to (`employee_id`),
 * who completed it in the field (`completed_by_employee_id`), and when/to whom it was last
 * communicated via WhatsApp. All optional (`null` = unassigned). Composite FKs keep every employee
 * inside the order's company.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['exit_orders', 'transfer_orders'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                $table->unsignedBigInteger('employee_id')->nullable()->after('requested_by_user_id');
                $table->unsignedBigInteger('completed_by_employee_id')->nullable()->after('employee_id');
                $table->unsignedBigInteger('notified_employee_id')->nullable()->after('completed_by_employee_id');
                $table->timestamp('notified_at')->nullable()->after('notified_employee_id');

                $table->index(['company_id', 'employee_id'], "{$tableName}_company_employee_idx");
                $table->index(['company_id', 'completed_by_employee_id'], "{$tableName}_company_completed_by_idx");

                $table->foreign(['employee_id', 'company_id'], "{$tableName}_employee_company_fk")
                    ->references(['id', 'company_id'])
                    ->on('employees')
                    ->restrictOnDelete();

                $table->foreign(['completed_by_employee_id', 'company_id'], "{$tableName}_completed_by_company_fk")
                    ->references(['id', 'company_id'])
                    ->on('employees')
                    ->restrictOnDelete();

                $table->foreign(['notified_employee_id', 'company_id'], "{$tableName}_notified_emp_company_fk")
                    ->references(['id', 'company_id'])
                    ->on('employees')
                    ->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['exit_orders', 'transfer_orders'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                $table->dropForeign("{$tableName}_employee_company_fk");
                $table->dropForeign("{$tableName}_completed_by_company_fk");
                $table->dropForeign("{$tableName}_notified_emp_company_fk");
                $table->dropIndex("{$tableName}_company_employee_idx");
                $table->dropIndex("{$tableName}_company_completed_by_idx");
            });

            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropColumn([
                    'employee_id',
                    'completed_by_employee_id',
                    'notified_employee_id',
                    'notified_at',
                ]);
            });
        }
    }
};
