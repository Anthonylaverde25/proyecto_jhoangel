<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\WeighingOrderEntity;
use App\Core\Enums\ShrunkCondition;
use App\Core\Enums\WeighingMethod;
use App\Core\Enums\WeighingSource;
use App\Core\Enums\WeighingTypeCode;
use App\Core\Exceptions\EntryOrderDomainException;
use App\Core\Exceptions\WeighingOrderDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\IWeighingOrderRepository;
use App\Core\Services\CaravanWeighingRecorder;
use App\Core\ValueObjects\WeighingReading;

/**
 * What a batch weighing and a paddock weighing share: who weighed, and handing each caravan the
 * average it received as an AVERAGE weight tied to the order.
 */
final class GroupWeighingRecorder
{
    public function __construct(
        private readonly IEmployeeRepository $employees,
        private readonly OrderCompletionResolver $completionResolver,
        private readonly CaravanWeighingRecorder $recorder,
        private readonly IWeighingOrderRepository $orders,
    ) {}

    /**
     * The day of the weighing, which cannot be ahead of today.
     *
     * @throws WeighingOrderDomainException
     */
    public function date(string $weighingDate): \DateTimeImmutable
    {
        $date = new \DateTimeImmutable($weighingDate);
        if ($date > new \DateTimeImmutable('today')) {
            throw WeighingOrderDomainException::domainError('La fecha del pesaje no puede ser futura.', 'FUTURE_DATE');
        }

        return $date;
    }

    /**
     * Who answers for the weighing and who did it in the field.
     *
     * @return array{responsable: ?string, completedByEmployeeId: ?int}
     *
     * @throws WeighingOrderDomainException
     */
    public function crew(int $companyId, ?int $employeeId, ?string $responsable, ?int $completedByEmployeeId, ?int $userId): array
    {
        if ($employeeId !== null) {
            $employee = $this->employees->findForCompany($employeeId, $companyId);
            if ($employee === null) {
                throw WeighingOrderDomainException::domainError(
                    'El responsable no es un empleado de esta empresa.',
                    'EMPLOYEE_NOT_FOUND'
                );
            }
            $responsable = trim($employee->firstName.' '.$employee->lastName);
        }

        try {
            $completedBy = $this->completionResolver->resolve($companyId, $completedByEmployeeId, $userId, $employeeId);
        } catch (EntryOrderDomainException $e) {
            throw WeighingOrderDomainException::domainError($e->getMessage(), 'EMPLOYEE_NOT_FOUND');
        }

        return ['responsable' => $responsable, 'completedByEmployeeId' => $completedBy];
    }

    /**
     * Each caravan receives its average, and the order marks it weighed.
     *
     * @param  array<int, float>  $weights  weight by caravan id
     */
    public function recordAverages(
        WeighingOrderEntity $order,
        array $weights,
        \DateTimeImmutable $date,
        WeighingTypeCode $type,
        ShrunkCondition $shrunkCondition,
        ?float $shrinkPct,
        ?string $time,
    ): void {
        $at = new \DateTimeImmutable;

        foreach ($weights as $caravanId => $weight) {
            $saved = $this->recorder->record($caravanId, new WeighingReading(
                weight: $weight,
                date: $date,
                type: $type,
                method: WeighingMethod::AVERAGE,
                source: WeighingSource::WEIGHING_ORDER,
                shrunkCondition: $shrunkCondition,
                shrinkPct: $shrinkPct,
                time: $time,
                notes: "Promedio de su categoría ({$order->getCode()})",
                weighingOrderId: $order->getId(),
            ));

            $order->animalByCaravanId($caravanId)?->markWeighed((int) $saved->getId(), $at);
        }

        $this->orders->saveAnimalLines($order);
    }
}
