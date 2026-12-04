<?php

declare(strict_types=1);

namespace App\Application\UseCases\TransferOrders;

use App\Core\Entities\TransferOrderEntity;
use App\Core\Exceptions\TransferOrderDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\ITransferOrderRepository;

/**
 * Records that a firm transfer order was communicated via WhatsApp to a staff member, storing
 * `notified_at`, `notified_employee_id`, and a timeline entry.
 */
final class RecordTransferOrderWhatsAppNotificationUseCase
{
    public function __construct(
        private readonly ITransferOrderRepository $repository,
        private readonly IEmployeeRepository $employees
    ) {
    }

    /**
     * @throws TransferOrderDomainException
     */
    public function __invoke(int $id, int $companyId, ?int $userId, int $employeeId): TransferOrderEntity
    {
        $order = $this->repository->findById($id, $companyId) ?? throw TransferOrderDomainException::notFound();

        $employee = $this->employees->findForCompany($employeeId, $companyId);
        if ($employee === null) {
            throw TransferOrderDomainException::domainError(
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
