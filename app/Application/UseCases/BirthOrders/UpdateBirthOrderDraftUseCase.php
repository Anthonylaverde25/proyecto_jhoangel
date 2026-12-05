<?php

declare(strict_types=1);

namespace App\Application\UseCases\BirthOrders;

use App\Application\DTOs\BirthOrders\EmitBirthOrderDTO;
use App\Application\Services\BirthOrderRosterBuilder;
use App\Core\Entities\BirthOrderEntity;
use App\Core\Exceptions\BirthOrderDomainException;
use App\Core\Interfaces\IBirthOrderRepository;
use App\Core\Interfaces\IEmployeeRepository;

/**
 * "Guardar cambios" on a draft: replaces its header and roll with what the screen shows now.
 */
final class UpdateBirthOrderDraftUseCase
{
    public function __construct(
        private readonly IBirthOrderRepository $repository,
        private readonly BirthOrderRosterBuilder $roster,
        private readonly IEmployeeRepository $employees
    ) {
    }

    /**
     * @throws BirthOrderDomainException
     */
    public function __invoke(int $id, EmitBirthOrderDTO $dto): BirthOrderEntity
    {
        $order = $this->repository->findById($id, $dto->companyId) ?? throw BirthOrderDomainException::notFound();

        $responsable = $dto->responsable;
        if ($dto->employeeId !== null) {
            $employee = $this->employees->findForCompany($dto->employeeId, $dto->companyId);
            if ($employee === null) {
                throw BirthOrderDomainException::domainError(
                    'El responsable no es un empleado de esta empresa.',
                    'EMPLOYEE_NOT_FOUND'
                );
            }
            $responsable = trim($employee->firstName . ' ' . $employee->lastName);
        }

        $order->updateDraft(
            $dto->periodStart,
            $dto->periodEnd,
            $responsable,
            $dto->observations,
            $this->roster->build($dto),
            $dto->employeeId,
            $dto->employeeIdProvided
        );

        return $this->repository->save($order, $dto->requestedByUserId);
    }
}
