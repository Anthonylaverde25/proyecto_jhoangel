<?php

declare(strict_types=1);

namespace App\Application\UseCases\TransferOrders;

use App\Core\Entities\TransferOrderEntity;
use App\Core\Exceptions\TransferOrderDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\ITransferOrderRepository;

/**
 * Assigns, reassigns, or clears (`null`) the responsible employee on an active transfer order,
 * recording the change in the order's history timeline.
 */
final class AssignTransferOrderUseCase
{
    public function __construct(
        private readonly ITransferOrderRepository $repository,
        private readonly IEmployeeRepository $employees
    ) {
    }

    /**
     * @throws TransferOrderDomainException
     */
    public function __invoke(int $id, int $companyId, ?int $userId, ?int $employeeId): TransferOrderEntity
    {
        $order = $this->repository->findById($id, $companyId) ?? throw TransferOrderDomainException::notFound();

        $previousId = $order->getEmployeeId();
        $previousName = $previousId !== null ? ($order->getAssigneeName() ?? $order->getResponsable()) : null;

        $nextName = null;
        if ($employeeId !== null) {
            $employee = $this->employees->findForCompany($employeeId, $companyId);
            if ($employee === null) {
                throw TransferOrderDomainException::domainError(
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
