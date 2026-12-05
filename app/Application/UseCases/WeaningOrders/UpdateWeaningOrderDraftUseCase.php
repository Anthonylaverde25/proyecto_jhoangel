<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeaningOrders;

use App\Application\DTOs\WeaningOrders\EmitWeaningOrderDTO;
use App\Application\Services\WeaningOrderRosterBuilder;
use App\Core\Entities\WeaningOrderEntity;
use App\Core\Exceptions\WeaningOrderDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\IWeaningOrderRepository;

/**
 * "Guardar cambios" on a draft: replaces its header, destinations and roll with what the screen
 * shows now.
 */
final class UpdateWeaningOrderDraftUseCase
{
    public function __construct(
        private readonly IWeaningOrderRepository $repository,
        private readonly WeaningOrderRosterBuilder $roster,
        private readonly IEmployeeRepository $employees
    ) {
    }

    /**
     * @throws WeaningOrderDomainException
     */
    public function __invoke(int $id, EmitWeaningOrderDTO $dto): WeaningOrderEntity
    {
        $order = $this->repository->findById($id, $dto->companyId) ?? throw WeaningOrderDomainException::notFound();

        // A draft may change its batches, and with them the activity it goes to.
        $activityId = $this->roster->destinationActivityFor($dto->destinations, $dto->companyId);
        [$destinations, $animals] = $this->roster->build($dto, $activityId);

        $responsable = $dto->responsable;
        if ($dto->employeeId !== null) {
            $employee = $this->employees->findForCompany($dto->employeeId, $dto->companyId);
            if ($employee === null) {
                throw WeaningOrderDomainException::domainError(
                    'El responsable no es un empleado de esta empresa.',
                    'EMPLOYEE_NOT_FOUND'
                );
            }
            $responsable = trim($employee->firstName . ' ' . $employee->lastName);
        }

        $order->updateDraft(
            $activityId,
            $dto->destinationMode,
            $dto->categoryMode,
            $dto->weaningType,
            $dto->weaningDate,
            $responsable,
            $dto->observations,
            $destinations,
            $animals,
            $dto->employeeId,
            $dto->employeeIdProvided
        );

        return $this->repository->save($order, $dto->requestedByUserId);
    }
}
