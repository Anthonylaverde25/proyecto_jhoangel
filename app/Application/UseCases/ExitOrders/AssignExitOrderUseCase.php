<?php

declare(strict_types=1);

namespace App\Application\UseCases\ExitOrders;

use App\Core\Entities\ExitOrderEntity;
use App\Core\Exceptions\ExitOrderDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\IExitOrderRepository;

/**
 * Assigns, reassigns, or clears (`null`) the responsible employee on an open exit order, recording
 * the change in the order's history timeline.
 */
final class AssignExitOrderUseCase
{
    public function __construct(
        private readonly IExitOrderRepository $orders,
        private readonly ExitOrderOfCompany $orderOfCompany,
        private readonly IEmployeeRepository $employees,
    ) {
    }

    public function __invoke(int $orderId, int $companyId, ?int $userId, ?int $employeeId): ExitOrderEntity
    {
        $order = ($this->orderOfCompany)($orderId, $companyId);

        $previousId = $order->getEmployeeId();
        $previousName = $previousId !== null ? ($order->getAssigneeName() ?? $order->getResponsable()) : null;

        $nextName = null;
        if ($employeeId !== null) {
            $employee = $this->employees->findForCompany($employeeId, $companyId);
            if ($employee === null) {
                throw ExitOrderDomainException::on('employee_id', 'El responsable no es un empleado de esta empresa.');
            }
            $nextName = trim($employee->firstName . ' ' . $employee->lastName);
        }

        if ($previousId === $employeeId) {
            return $order;
        }

        $order->assign($employeeId, $nextName);

        return $this->orders->save($order, $userId, null, [
            'action' => 'assignee_changed',
            'from_employee_id' => $previousId,
            'from_name' => $previousName,
            'to_employee_id' => $employeeId,
            'to_name' => $nextName,
        ]);
    }
}
