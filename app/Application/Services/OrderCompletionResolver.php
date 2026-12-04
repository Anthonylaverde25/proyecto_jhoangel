<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Exceptions\EntryOrderDomainException;
use App\Core\Interfaces\IEmployeeRepository;

/**
 * Resolves which staff member completed an order at closure time with zero extra clicks in the
 * happy path:
 * 1. Explicit `completed_by_employee_id` declared in the closing action (verified in company).
 * 2. The employee linked to the signed-in user (`company_user.employee_id`), if any.
 * 3. Fallback to the employee originally assigned to the order (or `null` when unassigned).
 */
final class OrderCompletionResolver
{
    public function __construct(private readonly IEmployeeRepository $employees)
    {
    }

    /**
     * @throws EntryOrderDomainException
     */
    public function resolve(
        int $companyId,
        ?int $explicitEmployeeId,
        ?int $actingUserId,
        ?int $assignedEmployeeId
    ): ?int {
        if ($explicitEmployeeId !== null) {
            $employee = $this->employees->findForCompany($explicitEmployeeId, $companyId);
            if ($employee === null) {
                throw EntryOrderDomainException::invalid(
                    'El operario seleccionado no pertenece a esta empresa.',
                    'EMPLOYEE_NOT_FOUND',
                    'completed_by_employee_id'
                );
            }

            return $employee->id;
        }

        if ($actingUserId !== null) {
            $actingEmployeeId = $this->employees->findEmployeeIdForUser($actingUserId, $companyId);
            if ($actingEmployeeId !== null) {
                return $actingEmployeeId;
            }
        }

        return $assignedEmployeeId;
    }
}
