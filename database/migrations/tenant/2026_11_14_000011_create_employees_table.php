<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Employees: the people who work for a company, with or without access to the system. A user is
 * the account (login); the employee is the person inside one company. The same person working
 * for two companies is two employees, never shared.
 *
 * The link lives on the access (company_user.employee_id), not on the employee: an employee with
 * no access simply has no company_user row, and removing an access drops the link with it.
 * It is nullable because external users (the veterinarian) are not employees.
 *
 * Existing accesses are not backfilled here (the phone is mandatory and unknown): in development
 * StaffEmployeeSeeder links them with sample data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('phone', 50);
            $table->timestamps();

            // Target of the composite FK from company_user: keeps an employee inside its company.
            $table->unique(['id', 'company_id'], 'employees_id_company_unique');
            $table->index(['company_id', 'last_name', 'first_name'], 'employees_company_name_idx');
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE employees ADD CONSTRAINT chk_employees_phone CHECK (TRIM(phone) <> '')");
        }

        Schema::table('company_user', function (Blueprint $table): void {
            $table->unsignedBigInteger('employee_id')->nullable()->after('user_id');

            // An employee holds at most one access.
            $table->unique('employee_id', 'company_user_employee_unique');
            $table->foreign(['employee_id', 'company_id'], 'company_user_employee_company_fk')
                ->references(['id', 'company_id'])
                ->on('employees')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('company_user', function (Blueprint $table): void {
            $table->dropForeign('company_user_employee_company_fk');
            $table->dropUnique('company_user_employee_unique');
        });

        Schema::table('company_user', function (Blueprint $table): void {
            $table->dropColumn('employee_id');
        });

        Schema::dropIfExists('employees');
    }
};
