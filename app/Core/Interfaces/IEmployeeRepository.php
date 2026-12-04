<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\EmployeeEntity;
use App\Core\ValueObjects\NewEmployeeData;

interface IEmployeeRepository
{
    /** Registers a person on the company's staff and returns the employee id. */
    public function create(int $companyId, NewEmployeeData $data): int;

    /**
     * The company's staff, by last name, each with its access when it has one.
     *
     * @return list<EmployeeEntity>
     */
    public function listForCompany(int $companyId): array;

    /** Finds one staff member scoped strictly to the given company. */
    public function findForCompany(int $employeeId, int $companyId): ?EmployeeEntity;

    /** Resolves the employee id linked to a signed-in user inside the given company, if any. */
    public function findEmployeeIdForUser(int $userId, int $companyId): ?int;
}
