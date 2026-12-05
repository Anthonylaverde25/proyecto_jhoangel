<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeighingOrders;

use App\Core\Entities\WeighingOrderEntity;
use App\Core\Exceptions\WeighingOrderDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\IWeighingOrderRepository;

/**
 * Records that a firm weighing order was communicated via WhatsApp to a staff member, storing
 * `notified_at`, `notified_employee_id`, and a timeline entry.
 */
final class RecordWeighingOrderWhatsAppNotificationUseCase
{
    public function __construct(
        private readonly IWeighingOrderRepository $repository,
        private readonly IEmployeeRepository $employees,
    ) {
    }

    /**
     * @throws WeighingOrderDomainException
     */
    public function __invoke(int $id, int $companyId, ?int $userId, int $employeeId): WeighingOrderEntity
    {
        $order = $this->repository->findById($id, $companyId) ?? throw WeighingOrderDomainException::notFound();

        $employee = $this->employees->findForCompany($employeeId, $companyId);
        if ($employee === null) {
            throw WeighingOrderDomainException::domainError(
                'El empleado seleccionado no pertenece a esta empresa.',
                'EMPLOYEE_NOT_FOUND'
            );
        }

        $order->recordWhatsAppNotification($employeeId);

        $employeeName = trim($employee->firstName . ' ' . $employee->lastName);

        return $this->repository->save($order, $userId, "Orden comunicada por WhatsApp a {$employeeName}", [
            'action' => 'whatsapp_notified',
            'employee_id' => $employeeId,
            'employee_name' => $employeeName,
        ]);
    }
}
