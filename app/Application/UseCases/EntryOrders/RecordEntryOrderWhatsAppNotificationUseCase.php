<?php

declare(strict_types=1);

namespace App\Application\UseCases\EntryOrders;

use App\Core\Entities\EntryOrderEntity;
use App\Core\Exceptions\EntryOrderDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\IEntryOrderRepository;

/**
 * Records that a firm entry order was communicated via WhatsApp to a staff member, storing
 * `notified_at`, `notified_employee_id`, and a timeline entry.
 */
final class RecordEntryOrderWhatsAppNotificationUseCase
{
    public function __construct(
        private readonly IEntryOrderRepository $repository,
        private readonly IEmployeeRepository $employees
    ) {
    }

    /**
     * @throws EntryOrderDomainException
     */
    public function __invoke(int $id, int $companyId, ?int $userId, int $employeeId): EntryOrderEntity
    {
        $order = $this->repository->findById($id, $companyId) ?? throw EntryOrderDomainException::notFound();

        $employee = $this->employees->findForCompany($employeeId, $companyId);
        if ($employee === null) {
            throw EntryOrderDomainException::invalid(
                'El empleado seleccionado no pertenece a esta empresa.',
                'EMPLOYEE_NOT_FOUND',
                'employee_id'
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
