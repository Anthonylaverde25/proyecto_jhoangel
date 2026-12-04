<?php

declare(strict_types=1);

namespace App\Application\UseCases\EntryOrders;

use App\Core\Entities\EntryOrderEntity;
use App\Core\Exceptions\EntryOrderDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\IEntryOrderRepository;

/**
 * Assigns, reassigns, or clears (`null`) the responsible employee on an open entry order, recording
 * the change in the order's history timeline.
 */
final class AssignEntryOrderUseCase
{
    public function __construct(
        private readonly IEntryOrderRepository $repository,
        private readonly IEmployeeRepository $employees
    ) {
    }

    /**
     * @throws EntryOrderDomainException
     */
    public function __invoke(int $id, int $companyId, ?int $userId, ?int $employeeId): EntryOrderEntity
    {
        $order = $this->repository->findById($id, $companyId) ?? throw EntryOrderDomainException::notFound();

        $previousId = $order->getEmployeeId();
        $previousName = $previousId !== null ? ($order->name('assignee') ?? $order->getTroop()->responsable) : null;

        $nextName = null;
        if ($employeeId !== null) {
            $employee = $this->employees->findForCompany($employeeId, $companyId);
            if ($employee === null) {
                throw EntryOrderDomainException::invalid(
                    'El responsable no es un empleado de esta empresa.',
                    'EMPLOYEE_NOT_FOUND',
                    'employee_id'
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
