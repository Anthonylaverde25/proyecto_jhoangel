<?php

declare(strict_types=1);

namespace App\Application\UseCases\ExitOrders;

use App\Core\Entities\ExitOrderEntity;
use App\Core\Exceptions\ExitOrderDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\IExitOrderRepository;

/**
 * Records that a firm exit order was communicated via WhatsApp to a staff member, storing
 * `notified_at`, `notified_employee_id`, and a timeline entry.
 */
final class RecordExitOrderWhatsAppNotificationUseCase
{
    public function __construct(
        private readonly IExitOrderRepository $orders,
        private readonly ExitOrderOfCompany $orderOfCompany,
        private readonly IEmployeeRepository $employees,
    ) {
    }

    public function __invoke(int $orderId, int $companyId, ?int $userId, int $employeeId): ExitOrderEntity
    {
        $order = ($this->orderOfCompany)($orderId, $companyId);

        $employee = $this->employees->findForCompany($employeeId, $companyId);
        if ($employee === null) {
            throw ExitOrderDomainException::on('employee_id', 'El empleado seleccionado no pertenece a esta empresa.');
        }

        $order->recordWhatsAppNotification($employeeId);

        $employeeName = trim($employee->firstName . ' ' . $employee->lastName);

        return $this->orders->save($order, $userId, null, [
            'action' => 'whatsapp_notified',
            'employee_id' => $employeeId,
            'employee_name' => $employeeName,
        ]);
    }
}
