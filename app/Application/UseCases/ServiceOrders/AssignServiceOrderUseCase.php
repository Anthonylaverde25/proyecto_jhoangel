<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Core\Entities\ServiceOrderEntity;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\IServiceOrderRepository;

/**
 * Assigns, reassigns, or clears (`null`) the responsible employee on an active service order,
 * recording the change in the order's history timeline.
 */
final class AssignServiceOrderUseCase
{
    public function __construct(
        private readonly IServiceOrderRepository $repository,
        private readonly IEmployeeRepository $employees
    ) {
    }

    /**
     * @throws ServiceOrderDomainException
     */
    public function __invoke(int $id, int $companyId, int $userId, ?int $employeeId): ServiceOrderEntity
    {
        $order = $this->repository->findById($id, $companyId) ?? throw ServiceOrderDomainException::notFound();

        if (!$order->getStatus()->isActive()) {
            throw ServiceOrderDomainException::domainError(
                "La orden {$order->getCode()} está {$order->getStatus()->label()}: no se puede cambiar el responsable.",
                'NOT_ASSIGNABLE'
            );
        }

        $previousId = $order->getEmployeeId();
        $previousName = $previousId !== null ? $order->getAssigneeName() : null;

        $nextName = null;
        if ($employeeId !== null) {
            $employee = $this->employees->findForCompany($employeeId, $companyId);
            if ($employee === null) {
                throw ServiceOrderDomainException::domainError(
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
