<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IMaleServiceAgeRepository;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Interfaces\IServicePlaceReader;
use App\Core\Services\ServiceStartPolicy;
use App\Core\ValueObjects\Place\PlaceBatch;

/**
 * Builds the batches of a place as the occupancy policy reads them: who is in each batch, whether
 * it is a breeding batch, in quarantine, or able to take a service. Shared by the place review at
 * the start (P12) and by what happens after it (P6, P13/P16).
 */
final class PlaceBatchReader
{
    public function __construct(
        private readonly IServicePlaceReader $reader,
        private readonly IBatchRepository $batches,
        private readonly IPaddockRepository $paddocks,
        private readonly IServiceOrderRepository $orders,
        private readonly ServiceStartPolicy $startPolicy,
        private readonly IMaleServiceAgeRepository $serviceAges,
    ) {
    }

    /**
     * @param list<int> $batchIds
     * @param list<int> $servedBatchIds
     * @param int|null $orderId the order being reviewed: its own batches never count as another order's
     * @param list<int> $includedBatchIds other batches the user said enter the service
     * @param list<int> $arrivingBatchIds batches that come to the place with a move
     * @return list<PlaceBatch>
     */
    public function read(array $batchIds, array $servedBatchIds, int $companyId, ?int $orderId = null, array $includedBatchIds = [], array $arrivingBatchIds = []): array
    {
        $animals = $this->reader->animalsOf($batchIds, $companyId);
        $serviceAge = $this->serviceAges->forCompany($companyId);
        $result = [];
        foreach ($batchIds as $batchId) {
            $entity = $this->batches->findById($batchId)
                ?? throw ServiceOrderDomainException::domainError("El lote con ID {$batchId} no existe.");

            $problem = null;
            try {
                $this->startPolicy->assertBatchCanStartService($entity, $this->orders->findUnclosedOrderOnBatch($batchId, $orderId));
            } catch (ServiceOrderDomainException $e) {
                $problem = $e->getMessage();
            }

            $result[] = new PlaceBatch(
                id: $batchId,
                name: $entity->getName(),
                served: in_array($batchId, $servedBatchIds, true),
                quarantine: $this->paddocks->findBatch($batchId, $companyId)?->isQuarantine() ?? false,
                breedingBatch: $entity->canBeChosenForService(),
                canBeServed: $problem === null,
                activityName: $entity->getActivityName(),
                animals: $animals[$batchId] ?? [],
                maleServiceAgeMonths: $serviceAge->months,
                included: in_array($batchId, $includedBatchIds, true) && !in_array($batchId, $servedBatchIds, true),
                arriving: in_array($batchId, $arrivingBatchIds, true),
                cannotBeServedBecause: $problem,
                activityCode: $entity->getActivityCode(),
                batchTypeId: $entity->getBatchTypeId(),
                batchTypeCode: $entity->getBatchTypeCode(),
            );
        }

        return $result;
    }
}
