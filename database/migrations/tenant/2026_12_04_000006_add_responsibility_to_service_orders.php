<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Links service orders to company staff: who each order is assigned to (`employee_id`), who
 * completed the field work (`completed_by_employee_id`), and when/to whom it was last communicated
 * via WhatsApp. All optional (`null` = unassigned). Composite FKs keep every employee inside the
 * order's company.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('employee_id')->nullable()->after('requested_by_user_id');
            $table->unsignedBigInteger('completed_by_employee_id')->nullable()->after('employee_id');
            $table->unsignedBigInteger('notified_employee_id')->nullable()->after('completed_by_employee_id');
            $table->timestamp('notified_at')->nullable()->after('notified_employee_id');

            $table->index(['company_id', 'employee_id'], 'service_orders_company_employee_idx');
            $table->index(['company_id', 'completed_by_employee_id'], 'service_orders_company_completed_by_idx');

            $table->foreign(['employee_id', 'company_id'], 'service_orders_employee_company_fk')
                ->references(['id', 'company_id'])
                ->on('employees')
                ->restrictOnDelete();

            $table->foreign(['completed_by_employee_id', 'company_id'], 'service_orders_completed_by_company_fk')
                ->references(['id', 'company_id'])
                ->on('employees')
                ->restrictOnDelete();

            $table->foreign(['notified_employee_id', 'company_id'], 'service_orders_notified_emp_company_fk')
                ->references(['id', 'company_id'])
                ->on('employees')
                ->restrictOnDelete();
        });

        $this->restoreOneActivePerBatchGuard();
    }

    public function down(): void
    {
        Schema::table('service_orders', function (Blueprint $table): void {
            $table->dropForeign('service_orders_employee_company_fk');
            $table->dropForeign('service_orders_completed_by_company_fk');
            $table->dropForeign('service_orders_notified_emp_company_fk');
            $table->dropIndex('service_orders_company_employee_idx');
            $table->dropIndex('service_orders_company_completed_by_idx');
        });

        Schema::table('service_orders', function (Blueprint $table): void {
            $table->dropColumn([
                'employee_id',
                'completed_by_employee_id',
                'notified_employee_id',
                'notified_at',
            ]);
        });

        $this->restoreOneActivePerBatchGuard();
    }

    /**
     * SQLite rebuilds the table to add/drop a foreign key and recreates its indexes without their
     * WHERE clause: the partial "one active service per batch" index would become a plain unique
     * index over batch_id. It is put back as it was. MySQL keeps its generated-column guard.
     */
    private function restoreOneActivePerBatchGuard(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS uq_so_one_active_per_batch');
        DB::statement(
            "CREATE UNIQUE INDEX uq_so_one_active_per_batch ON service_orders (batch_id) WHERE status IN ('DRAFT', 'APPROVED')"
        );
    }
};
