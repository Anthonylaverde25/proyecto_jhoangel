<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeaningOrders;

use App\Core\Entities\WeaningOrderEntity;
use App\Core\Exceptions\WeaningOrderDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\IWeaningOrderRepository;

/**
 * Assigns, reassigns, or clears (`null`) the responsible employee on an active weaning order,
 * recording the change in the order's history timeline.
 */
final class AssignWeaningOrderUseCase
{
    public function __construct(
        private readonly IWeaningOrderRepository $repository,
        private readonly IEmployeeRepository $employees
    ) {
    }

    /**
     * @throws WeaningOrderDomainException
     */
    public function __invoke(int $id, int $companyId, ?int $userId, ?int $employeeId): WeaningOrderEntity
    {
        $order = $this->repository->findById($id, $companyId) ?? throw WeaningOrderDomainException::notFound();

        $previousId = $order->getEmployeeId();
        $previousName = $previousId !== null ? ($order->getAssigneeName() ?? $order->getResponsable()) : null;

        $nextName = null;
        if ($employeeId !== null) {
            $employee = $this->employees->findForCompany($employeeId, $companyId);
            if ($employee === null) {
                throw WeaningOrderDomainException::domainError(
                    'El responsable no es un empleado de esta empresa.',
                    'EMPLOYEE_NOT_FOUND'
                );
            }
            $nextName = trim($employee->firstName . ' ' . $employee->lastName);
        }

        if ($previousId === $employeeId) {
            return $order;
        }

        $order->assign($employeeId, $nextName);

        return $this->repository->save($order, $userId, null, [
            'action' => 'assignee_changed',
            'from_employee_id' => $previousId,
            'from_name' => $previousName,
            'to_employee_id' => $employeeId,
            'to_name' => $nextName,
        ]);
    }
}
