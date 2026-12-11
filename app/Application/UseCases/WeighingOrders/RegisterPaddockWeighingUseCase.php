<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeighingOrders;

use App\Application\DTOs\RegisterPaddockWeighingDTO;
use App\Application\Services\GroupWeighingRecorder;
use App\Application\Services\PaddockWeighingPlanner;
use App\Application\Services\WeighingOrderCodeGenerator;
use App\Core\Entities\WeighingOrderAnimalEntity;
use App\Core\Entities\WeighingOrderEntity;
use App\Core\Enums\BatchWeightCause;
use App\Core\Exceptions\WeighingOrderDomainException;
use App\Core\Interfaces\IWeighingOrderRepository;
use App\Core\Services\BatchWeightService;
use App\Core\ValueObjects\CategoryAverageWeighing;
use Illuminate\Support\Facades\DB;

/**
 * Registers the weighing of a paddock: every batch grazing it went through the chute in one pass.
 *
 * One order keeps the pass, but the weight belongs to each batch: each caravan receives the average
 * of its group, and each batch weighed gets its point on the curve. The paddock keeps no weight of
 * its own, since the batches on it change with every rotation.
 */
final class RegisterPaddockWeighingUseCase
{
    public function __construct(
        private readonly PaddockWeighingPlanner $planner,
        private readonly IWeighingOrderRepository $orders,
        private readonly WeighingOrderCodeGenerator $codes,
        private readonly GroupWeighingRecorder $recorder,
        private readonly BatchWeightService $batchWeightService,
    ) {}

    /**
     * @throws WeighingOrderDomainException
     */
    public function __invoke(RegisterPaddockWeighingDTO $dto): WeighingOrderEntity
    {
        $date = $this->recorder->date($dto->weighingDate);
        $crew = $this->recorder->crew($dto->companyId, $dto->employeeId, $dto->responsable, $dto->completedByEmployeeId, $dto->userId);

        return DB::transaction(function () use ($dto, $date, $crew): WeighingOrderEntity {
            $plan = $this->planner->plan($dto);

            $order = WeighingOrderEntity::registerPaddockWeighing(
                companyId: $dto->companyId,
                code: $this->codes->next($dto->companyId, new \DateTimeImmutable),
                type: $dto->type,
                paddockId: $dto->paddockId,
                shrunkCondition: $dto->shrunkCondition,
                shrinkPct: $dto->shrinkPct,
                weighingDate: $dto->weighingDate,
                weighingTime: $dto->weighingTime,
                requestedByUserId: $dto->userId,
                responsable: $crew['responsable'],
                observations: $dto->observations,
                measure: $plan['measure'],
                animals: array_map(
                    static fn (int $id) => new WeighingOrderAnimalEntity(null, $id, $plan['batchOf'][$id]),
                    array_keys($plan['weights'])
                ),
                employeeId: $dto->employeeId,
                completedByEmployeeId: $crew['completedByEmployeeId'],
            );

            $order = $this->orders->create($order, $dto->userId);
            $this->recorder->recordAverages($order, $plan['weights'], $date, $dto->type, $dto->shrunkCondition, $dto->shrinkPct, $dto->weighingTime);

            $weighedBatches = array_unique(array_map(
                static fn (CategoryAverageWeighing $a): int => (int) $a->batchId,
                $plan['averages']
            ));
            foreach ($weighedBatches as $batchId) {
                $this->batchWeightService->recalculateBatchWeight($batchId, BatchWeightCause::CONTROL, $date, $dto->type, $order->getId());
            }

            return $this->orders->findById((int) $order->getId(), $dto->companyId) ?? $order;
        });
    }
}
