<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Application\DTOs\ServiceOrders\CloseServiceOrderByAiDTO;
use App\Application\DTOs\RegisterGestationDiagnosisDTO;
use App\Application\DTOs\ServiceOrders\CloseServiceOrderDiagnosisDTO;
use App\Application\Services\AiServiceOrderClosingPolicy;
use App\Core\Entities\ServiceOrderEntity;
use App\Core\Entities\TransferOrderEntity;
use App\Core\Enums\ServiceClosureBullAction;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderRepository;

/**
 * "Cerrar orden" from an AI client, with the same decisions as the screen: vientres declared
 * without diagnosis, the bulls still in the batch (move now, schedule, stay), the non-pregnant
 * females that would stay with them (out of the batch or into a continuation order) and where the
 * final empties go. It goes through the screen's closing, so every rule holds; here only the
 * combinations that make no sense are refused in plain words, and destinations are checked.
 */
final class CloseServiceOrderByAiUseCase
{
    public function __construct(
        private readonly IServiceOrderRepository $serviceOrderRepository,
        private readonly CloseServiceOrderDiagnosisUseCase $closeDiagnosis,
        private readonly AiServiceOrderClosingPolicy $policy
    ) {
    }

    /**
     * @return array{order: ServiceOrderEntity, already_closed: bool, continuation_order: ?ServiceOrderEntity, transfer_order: ?TransferOrderEntity, moved_female_ids: int[], breeding_steps: list<array<string, mixed>>}
     *
     * @throws ServiceOrderDomainException
     * @throws \App\Core\Exceptions\BreedingStepException what is left to answer about the pregnant ones
     */
    public function __invoke(CloseServiceOrderByAiDTO $dto): array
    {
        $order = $this->serviceOrderRepository->findById($dto->serviceOrderId, $dto->companyId)
            ?? throw ServiceOrderDomainException::domainError('La orden de servicio no existe.');

        // A retried call: the order was closed that same day.
        if ($order->getStatus() === ServiceOrderStatus::SUCCESS && $order->getDiagnosisCompletedAt() === $dto->closingDate) {
            return ['order' => $order, 'already_closed' => true, 'continuation_order' => null, 'transfer_order' => null, 'moved_female_ids' => [], 'breeding_steps' => []];
        }

        $blocker = $this->policy->statusBlocker($order);
        if ($blocker !== null) {
            throw ServiceOrderDomainException::domainError($blocker);
        }

        $this->assertDecisions($dto, $order);

        try {
            $result = ($this->closeDiagnosis)(new CloseServiceOrderDiagnosisDTO(
                serviceOrderId: $dto->serviceOrderId,
                companyId: $dto->companyId,
                userId: $dto->userId,
                closingDate: $dto->closingDate,
                roundDate: $dto->closingDate,
                // Stated at the closing, as the screen sends them: the closing decides where the empties go.
                diagnoses: array_merge(
                    array_map(static fn (int $femaleId): RegisterGestationDiagnosisDTO => new RegisterGestationDiagnosisDTO(
                        caravanId: $femaleId,
                        serviceOrderId: $dto->serviceOrderId,
                        isPregnant: true,
                        diagnosisDate: $dto->closingDate,
                        userId: $dto->userId
                    ), $dto->pregnantFemaleIds),
                    array_map(static fn (int $femaleId): RegisterGestationDiagnosisDTO => new RegisterGestationDiagnosisDTO(
                        caravanId: $femaleId,
                        serviceOrderId: $dto->serviceOrderId,
                        isPregnant: false,
                        diagnosisDate: $dto->closingDate,
                        userId: $dto->userId
                    ), $dto->emptyFemaleIds)
                ),
                notDiagnosed: $dto->notDiagnosed,
                emptiesTargetBatchId: $dto->emptiesTargetBatchId,
                bullAction: $dto->bullAction,
                bullDestinationBatchId: $dto->bullDestinationBatchId,
                scheduledMovementDate: $dto->scheduledMovementDate,
                remainingFemalesAction: $dto->remainingFemalesAction,
                remainingFemalesTargetBatchId: $dto->remainingFemalesTargetBatchId,
                observations: $dto->observations,
                conceptionOrigins: $dto->conceptionOrigins,
                breedingSteps: $dto->breedingSteps
            ));
        } catch (ServiceOrderDomainException $e) {
            throw $this->withPendingTags($e, $dto);
        }

        return ['already_closed' => false] + $result;
    }

    /**
     * @throws ServiceOrderDomainException
     */
    private function assertDecisions(CloseServiceOrderByAiDTO $dto, ServiceOrderEntity $order): void
    {
        $needsBulls = $this->policy->needsBullDecision($order);

        if (!$needsBulls && ($dto->bullAction !== null || $dto->remainingFemalesAction !== null)) {
            throw ServiceOrderDomainException::domainError('La orden no tiene toros en el lote: no hay nada que decidir sobre ellos.');
        }

        if ($needsBulls && $dto->bullAction === null) {
            throw ServiceOrderDomainException::domainError('Los toros siguen en el lote: indicá si se trasladan ahora, si se programa su traslado o si permanecen.');
        }

        $keepsBulls = $needsBulls && $dto->bullAction !== ServiceClosureBullAction::MOVE_NOW;
        if ($keepsBulls && $dto->emptiesTargetBatchId !== null) {
            throw ServiceOrderDomainException::domainError(
                'Con los toros en el lote, las vacías salen con la decisión sobre los vientres no preñados que quedan (sacarlos o seguir el servicio).'
            );
        }

        if (!$keepsBulls && $dto->remainingFemalesAction !== null) {
            throw ServiceOrderDomainException::domainError('Sólo se decide sobre los vientres no preñados cuando los toros quedan en el lote.');
        }

        // Leaving now without a batch said, each bull goes back to his origin (the withdrawal refuses
        // a bull whose origin is unknown); a scheduled transfer needs its batch.
        if ($dto->bullAction === ServiceClosureBullAction::SCHEDULE && $dto->bullDestinationBatchId === null) {
            throw ServiceOrderDomainException::domainError('Indicá el lote al que van los toros.');
        }

        $this->policy->assertDestination($dto->emptiesTargetBatchId, $order, 'las vacías');
        $this->policy->assertDestination($dto->bullAction !== ServiceClosureBullAction::STAY ? $dto->bullDestinationBatchId : null, $order, 'los toros');
        $this->policy->assertDestination($dto->remainingFemalesTargetBatchId, $order, 'los vientres no preñados');
    }

    /** A closing refused for pending vientres names them, so the user knows which ones. */
    private function withPendingTags(ServiceOrderDomainException $e, CloseServiceOrderByAiDTO $dto): ServiceOrderDomainException
    {
        $ids = $e->getContext()['pending_female_ids'] ?? null;
        if ($e->getReasonCode() !== 'PENDING_DIAGNOSES' || !is_array($ids) || $ids === []) {
            return $e;
        }

        $tags = [];
        foreach ($this->serviceOrderRepository->getDiagnosisDetail($dto->serviceOrderId, $dto->companyId)['females'] as $female) {
            if (in_array((int) $female['female_caravan_id'], $ids, true)) {
                $tags[] = (string) $female['identification'];
            }
        }

        return ServiceOrderDomainException::domainError(
            $e->getMessage() . ' Pendientes: ' . implode(', ', $tags) . '. Cargá su tacto o declaralos sin diagnóstico con el motivo.'
        );
    }
}
