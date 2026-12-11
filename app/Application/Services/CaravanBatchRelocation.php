<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\CaravanMovementEntity;
use App\Core\Enums\BatchWeightCause;
use App\Core\Enums\CategoryChangeSource;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\ICaravanMovementRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Exceptions\DomainException;
use App\Core\Services\BatchWeightService;
use App\Core\ValueObjects\TerminalBatchTypes;

/**
 * Moves animals to another batch the supported way: the batch change, one movement per animal and
 * the aggregate weight of every batch involved.
 *
 * The movement goes through the movement repository (Eloquent), so its observers run: an animal
 * leaving a serviced batch ends her exposure that day. A replacement heifer that lands in an
 * Invernada batch stops being replacement (ReplacementReleaseOnFattening). An animal only enters a
 * batch whose type receives it (BatchEntryGuard), and never a death or exit batch: those are declared
 * facts with their own flows ("Registrar muerte", an exit order), not a place to set animals aside.
 */
final class CaravanBatchRelocation
{
    public function __construct(
        private readonly ICaravanRepository $caravanRepository,
        private readonly ICaravanMovementRepository $movementRepository,
        private readonly BatchWeightService $batchWeightService,
        private readonly ReplacementReleaseOnFattening $replacementRelease,
        private readonly IBatchRepository $batchRepository,
        private readonly BatchEntryGuard $entryGuard
    ) {
    }

    /**
     * @param int[] $caravanIds
     * @return int[] the caravans actually moved
     *
     * @throws \App\Core\Exceptions\BatchDoesNotTakeCategoryException an animal the batch type does not receive
     * @throws DomainException the target is a death or exit batch
     */
    public function relocate(array $caravanIds, int $companyId, int $targetBatchId, string $movementDate, string $observations, ?int $userId = null): array
    {
        $toMove = [];
        foreach (array_unique($caravanIds) as $caravanId) {
            $caravan = $this->caravanRepository->findById((int) $caravanId);
            if ($caravan !== null && $caravan->getBatchId() !== $targetBatchId) {
                $toMove[] = $caravan;
            }
        }

        if ($toMove === []) {
            return [];
        }

        // The door of the batch, before anything moves.
        $target = $this->batchRepository->findById($targetBatchId);
        if ($target !== null && TerminalBatchTypes::contains($target->getBatchTypeCode())) {
            throw new DomainException($target->getBatchTypeCode() === TerminalBatchTypes::DEATH
                ? "«{$target->getName()}» es el lote de muertes: una baja se registra con «Registrar muerte». Elegí otro lote."
                : "«{$target->getName()}» es el lote de egresos: una salida se registra con una orden de egreso. Elegí otro lote.");
        }
        if ($target !== null) {
            $this->entryGuard->assertEnters($toMove, $target);
        }

        // Closing point of every composition about to change, before anything moves.
        $sourceBatchIds = [];
        foreach ($toMove as $caravan) {
            if ($caravan->getBatchId() !== null) {
                $sourceBatchIds[$caravan->getBatchId()] = true;
            }
        }
        foreach (array_keys($sourceBatchIds) as $sourceBatchId) {
            $this->batchWeightService->snapshotBeforeMovement((int) $sourceBatchId);
        }
        $this->batchWeightService->snapshotBeforeMovement($targetBatchId);

        $this->caravanRepository->moveCaravansToBatch(
            array_map(fn ($caravan) => (int) $caravan->getId(), $toMove),
            $targetBatchId
        );

        $date = new \DateTimeImmutable(substr($movementDate, 0, 10));
        foreach ($toMove as $caravan) {
            $movement = $this->movementRepository->save(new CaravanMovementEntity(
                id: null,
                caravanId: (int) $caravan->getId(),
                companyId: $companyId,
                renspa: $caravan->getRenspa() !== '' ? $caravan->getRenspa() : 'NO_DEFINIDO',
                type: 'TRANSFER',
                movementDate: $date,
                observations: $observations,
                fromBatchId: $caravan->getBatchId(),
                toBatchId: $targetBatchId
            ));

            $this->replacementRelease->release(
                caravan: $caravan,
                targetBatchId: $targetBatchId,
                occurredOn: $date->format('Y-m-d'),
                source: CategoryChangeSource::MOVEMENT,
                sourceId: $movement->getId(),
                userId: $userId
            );
        }

        foreach (array_keys($sourceBatchIds) as $sourceBatchId) {
            $this->batchWeightService->recalculateBatchWeight((int) $sourceBatchId, BatchWeightCause::MOVEMENT_OUT);
        }
        $this->batchWeightService->recalculateBatchWeight($targetBatchId, BatchWeightCause::MOVEMENT_IN);

        return array_map(fn ($caravan) => (int) $caravan->getId(), $toMove);
    }
}
