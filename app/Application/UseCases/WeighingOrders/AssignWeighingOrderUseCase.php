<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeighingOrders;

use App\Core\Entities\WeighingOrderEntity;
use App\Core\Exceptions\WeighingOrderDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\IWeighingOrderRepository;

/**
 * Assigns, reassigns, or clears (`null`) the responsible employee on an active weighing order,
 * recording the change in the order's history timeline.
 */
final class AssignWeighingOrderUseCase
{
    public function __construct(
        private readonly IWeighingOrderRepository $repository,
        private readonly IEmployeeRepository $employees,
    ) {
    }

    /**
     * @throws WeighingOrderDomainException
     */
    public function __invoke(int $id, int $companyId, ?int $userId, ?int $employeeId): WeighingOrderEntity
    {
        $order = $this->repository->findById($id, $companyId) ?? throw WeighingOrderDomainException::notFound();

        if (!$order->getStatus()->isActive()) {
            throw WeighingOrderDomainException::domainError(
                "La orden {$order->getCode()} está {$order->getStatus()->label()}: no se puede cambiar el responsable.",
                'NOT_ASSIGNABLE'
            );
        }

        $previousId = $order->getEmployeeId();
        $previousName = $previousId !== null ? ($order->getAssigneeName() ?? $order->getResponsable()) : null;

        $nextName = null;
        if ($employeeId !== null) {
            $employee = $this->employees->findForCompany($employeeId, $companyId);
            if ($employee === null) {
                throw WeighingOrderDomainException::domainError(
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

        $note = match (true) {
            $nextName !== null && $previousName !== null => "Responsable cambiado de {$previousName} a {$nextName}",
            $nextName !== null => "Responsable asignado: {$nextName}",
            $previousName !== null => "Responsable quitado (era {$previousName})",
            default => 'Responsable actualizado',
        };

        return $this->repository->save($order, $userId, $note, [
            'action' => 'assignee_changed',
            'from_employee_id' => $previousId,
            'from_name' => $previousName,
            'to_employee_id' => $employeeId,
            'to_name' => $nextName,
        ]);
    }
}
