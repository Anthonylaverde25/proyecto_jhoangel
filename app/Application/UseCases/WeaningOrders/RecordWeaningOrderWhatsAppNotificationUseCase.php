<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeaningOrders;

use App\Core\Entities\WeaningOrderEntity;
use App\Core\Exceptions\WeaningOrderDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\IWeaningOrderRepository;

/**
 * Records that a firm weaning order was communicated via WhatsApp to a staff member, storing
 * `notified_at`, `notified_employee_id`, and a timeline entry.
 */
final class RecordWeaningOrderWhatsAppNotificationUseCase
{
    public function __construct(
        private readonly IWeaningOrderRepository $repository,
        private readonly IEmployeeRepository $employees
    ) {
    }

    /**
     * @throws WeaningOrderDomainException
     */
    public function __invoke(int $id, int $companyId, ?int $userId, int $employeeId): WeaningOrderEntity
    {
        $order = $this->repository->findById($id, $companyId) ?? throw WeaningOrderDomainException::notFound();

        $employee = $this->employees->findForCompany($employeeId, $companyId);
        if ($employee === null) {
            throw WeaningOrderDomainException::domainError(
                'El empleado seleccionado no pertenece a esta empresa.',
                'EMPLOYEE_NOT_FOUND'
            );
        }

        $order->recordWhatsAppNotification($employeeId);

        $employeeName = trim($employee->firstName . ' ' . $employee->lastName);

        return $this->repository->save($order, $userId, null, [
            'action' => 'whatsapp_notified',
            'employee_id' => $employeeId,
            'employee_name' => $employeeName,
        ]);
    }
}
