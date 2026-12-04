<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Entities\EmployeeEntity;
use App\Core\Enums\SystemRole;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\ValueObjects\NewEmployeeData;
use Illuminate\Support\Facades\DB;

final class DatabaseEmployeeRepository implements IEmployeeRepository
{
    public function create(int $companyId, NewEmployeeData $data): int
    {
        $now = now();

        return (int) DB::table('employees')->insertGetId([
            'company_id' => $companyId,
            'first_name' => $data->firstName,
            'last_name' => $data->lastName,
            'phone' => $data->phone,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function listForCompany(int $companyId): array
    {
        return DB::table('employees')
            ->leftJoin('company_user', 'company_user.employee_id', '=', 'employees.id')
            ->leftJoin('users', 'users.id', '=', 'company_user.user_id')
            ->leftJoin('roles', 'roles.id', '=', 'company_user.role_id')
            ->where('employees.company_id', $companyId)
            ->orderBy('employees.last_name')
            ->orderBy('employees.first_name')
            ->get([
                'employees.id',
                'employees.company_id',
                'employees.first_name',
                'employees.last_name',
                'employees.phone',
                'users.email as access_email',
                'roles.code as access_role',
            ])
            ->map(fn (object $row) => new EmployeeEntity(
                id: (int) $row->id,
                companyId: (int) $row->company_id,
                firstName: (string) $row->first_name,
                lastName: (string) $row->last_name,
                phone: (string) $row->phone,
                accessEmail: $row->access_email !== null ? (string) $row->access_email : null,
                accessRole: $row->access_role !== null ? SystemRole::from((string) $row->access_role) : null,
            ))
            ->values()
            ->all();
    }

    public function findForCompany(int $employeeId, int $companyId): ?EmployeeEntity
    {
        $row = DB::table('employees')
            ->leftJoin('company_user', 'company_user.employee_id', '=', 'employees.id')
            ->leftJoin('users', 'users.id', '=', 'company_user.user_id')
            ->leftJoin('roles', 'roles.id', '=', 'company_user.role_id')
            ->where('employees.id', $employeeId)
            ->where('employees.company_id', $companyId)
            ->first([
                'employees.id',
                'employees.company_id',
                'employees.first_name',
                'employees.last_name',
                'employees.phone',
                'users.email as access_email',
                'roles.code as access_role',
            ]);

        if ($row === null) {
            return null;
        }

        return new EmployeeEntity(
            id: (int) $row->id,
            companyId: (int) $row->company_id,
            firstName: (string) $row->first_name,
            lastName: (string) $row->last_name,
            phone: (string) $row->phone,
            accessEmail: $row->access_email !== null ? (string) $row->access_email : null,
            accessRole: $row->access_role !== null ? SystemRole::from((string) $row->access_role) : null,
        );
    }

    public function findEmployeeIdForUser(int $userId, int $companyId): ?int
    {
        $employeeId = DB::table('company_user')
            ->where('user_id', $userId)
            ->where('company_id', $companyId)
            ->value('employee_id');

        return $employeeId !== null ? (int) $employeeId : null;
    }
}
