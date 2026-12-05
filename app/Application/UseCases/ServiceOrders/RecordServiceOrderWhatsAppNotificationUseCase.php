<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Core\Entities\ServiceOrderEntity;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\IServiceOrderRepository;

/**
 * Records that a firm, still-open service order was communicated via WhatsApp to a staff member,
 * storing `notified_at`, `notified_employee_id`, and a timeline entry.
 */
final class RecordServiceOrderWhatsAppNotificationUseCase
{
    public function __construct(
        private readonly IServiceOrderRepository $repository,
        private readonly IEmployeeRepository $employees
    ) {
    }

    /**
     * @throws ServiceOrderDomainException
     */
    public function __invoke(int $id, int $companyId, int $userId, int $employeeId): ServiceOrderEntity
    {
        $order = $this->repository->findById($id, $companyId) ?? throw ServiceOrderDomainException::notFound();

        $employee = $this->employees->findForCompany($employeeId, $companyId);
        if ($employee === null) {
            throw ServiceOrderDomainException::domainError(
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
