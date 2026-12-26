<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Application\DTOs\ServiceOrders\CloseServiceOrderDiagnosisDTO;
use App\Application\DTOs\ServiceOrders\MarkFemalesNotDiagnosedDTO;
use App\Application\DTOs\ServiceOrders\StartBatchServiceOrderDTO;
use App\Application\DTOs\TransferOrders\EmitTransferOrderDTO;
use App\Application\Services\BreedingStepReview;
use App\Application\Services\CaravanBatchRelocation;
use App\Application\Services\ConceptionOriginReview;
use App\Application\Services\OrderCompletionResolver;
use App\Application\Services\ServiceBullWithdrawal;
use App\Application\UseCases\Batches\PassToBreedingUseCase;
use App\Application\UseCases\Batches\StartBatchServiceOrderUseCase;
use App\Application\UseCases\Caravans\RegisterGestationDiagnosisUseCase;
use App\Application\UseCases\TransferOrders\CreateTransferOrderUseCase;
use App\Core\Entities\ServiceOrderEntity;
use App\Core\Entities\TransferOrderEntity;
use App\Core\Enums\FemaleReproductiveVerdict;
use App\Core\Enums\ServiceClosureBullAction;
use App\Core\Enums\ServiceClosureRemainingFemalesAction;
use App\Core\Enums\ServiceEntryKind;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\BreedingStepException;
use App\Core\Exceptions\ConceptionOriginException;
use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IServiceOrderInseminationRepository;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\ValueObjects\ServicePlaceChoice;
use App\Models\Caravan;
use Illuminate\Support\Facades\DB;

/**
 * Closes a service order by its pregnancy diagnosis ("Cerrar orden").
 *
 * 1. The verdicts still missing are registered (screen) — the sheet path registers them before.
 * 2. Every female must have a final verdict as of the closing day: an empty scanned while still
 *    exposed is not final. Otherwise nothing is kept (one transaction) and the pending are named.
 *    A female whose months point to days before this service waits for the user's word on when she
 *    got pregnant (ConceptionOriginReview).
 * 3. Bulls still in the batch (an order closed in service): they leave now, leave on a scheduled
 *    day (issued transfer order) or stay. When they do not leave now, the non-pregnant females
 *    that would stay with them either leave the batch now or go on in a continuation order:
 *    otherwise they would be exposed with no order recording it.
 * 4. The order is closed (SUCCESS) and its pregnancy rate fixed.
 * 5. The pregnant females of each Recría batch become Cría as the user answered (PassToBreeding),
 *    after the close so neither the days of service nor the rate change.
 */
final class CloseServiceOrderDiagnosisUseCase
{
    public function __construct(
        private readonly IServiceOrderRepository $serviceOrderRepository,
        private readonly IBatchRepository $batchRepository,
        private readonly RegisterGestationDiagnosisUseCase $registerDiagnosis,
        private readonly MarkFemalesNotDiagnosedUseCase $markNotDiagnosed,
        private readonly ServiceBullWithdrawal $bullWithdrawal,
        private readonly CaravanBatchRelocation $relocation,
        private readonly StartBatchServiceOrderUseCase $startServiceOrder,
        private readonly CreateTransferOrderUseCase $createTransferOrder,
        private readonly IServiceOrderInseminationRepository $inseminations,
        private readonly OrderCompletionResolver $completionResolver,
        private readonly IServiceOrderPlaceRepository $places,
        private readonly ConceptionOriginReview $conceptionOrigins,
        private readonly BreedingStepReview $breedingReview,
        private readonly PassToBreedingUseCase $passToBreeding
    ) {
    }

    /**
     * @return array{order: ServiceOrderEntity, continuation_order: ?ServiceOrderEntity, transfer_order: ?TransferOrderEntity, moved_female_ids: int[], conception_warnings: list<string>, breeding_steps: list<array<string, mixed>>}
     *
     * @throws ServiceOrderDomainException
     */
    public function __invoke(CloseServiceOrderDiagnosisDTO $dto): array
    {
        $order = $this->loadOrder($dto);
        if (!$order->acceptsDiagnosis()) {
            throw ServiceOrderDomainException::domainError(
                $order->getStatus() === ServiceOrderStatus::SUCCESS
                    ? "La orden {$order->getCode()} ya está cerrada."
                    : "La orden {$order->getCode()} no está en servicio ni esperando diagnóstico."
            );
        }

        $closingDate = $this->assertDay($dto->closingDate, 'cierre');
        if ($closingDate < $this->assertDay($dto->roundDate, 'la ronda')) {
            throw ServiceOrderDomainException::domainError('La fecha de cierre no puede ser anterior a la de la ronda de diagnóstico.');
        }

        try {
            return DB::transaction(fn (): array => $this->close($dto, $order, $closingDate));
        } catch (ServiceOrderDomainException|ConceptionOriginException|BreedingStepException $e) {
            throw $e;
        } catch (DomainException $e) {
            // Errors of the diagnosis, the continuation or the transfer order, shown as they are.
            throw ServiceOrderDomainException::domainError($e->getMessage());
        }
    }

    /**
     * @return array{order: ServiceOrderEntity, continuation_order: ?ServiceOrderEntity, transfer_order: ?TransferOrderEntity, moved_female_ids: int[], conception_warnings: list<string>, breeding_steps: list<array<string, mixed>>}
     *
     * @throws DomainException
     */
    private function close(CloseServiceOrderDiagnosisDTO $dto, ServiceOrderEntity $order, string $closingDate): array
    {
        $orderId = (int) $order->getId();

        // 1. Verdicts of step 1.
        $conceptionWarnings = [];
        foreach ($dto->diagnoses as $diagnosis) {
            // The closing decides where an empty still with the bulls goes (step 3).
            $warning = ($this->registerDiagnosis)($diagnosis->atClosing(), $dto->companyId)->conceptionWarning();
            if ($warning !== null) {
                $conceptionWarnings[] = $warning['message'];
            }
        }

        if ($dto->notDiagnosed !== []) {
            ($this->markNotDiagnosed)(new MarkFemalesNotDiagnosedDTO(
                serviceOrderId: $orderId,
                companyId: $dto->companyId,
                userId: $dto->userId,
                roundDate: $dto->roundDate,
                females: $dto->notDiagnosed,
                duringClosing: true
            ));
        }

        // AI (semen S-B): closing ends the service too (DB5); the never inseminated just get their note.
        if ($order->isInsemination() && $dto->notInseminatedReasons !== []) {
            $this->inseminations->setNotInseminatedReasons($orderId, EndInseminationServiceUseCase::notInseminatedOnly($order, $dto->notInseminatedReasons));
        }

        // 2. Every female with a final verdict as of the closing day.
        $order = $this->loadOrder($dto);
        // Checked with the verdicts of this closing in: one stated again counts on its new day.
        $dayProblem = $order->closingDayProblem($closingDate);
        if ($dayProblem !== null) {
            throw ServiceOrderDomainException::domainError($dayProblem);
        }
        $summary = $order->getDiagnosisSummary($closingDate);
        if ($summary->pendingCount() > 0) {
            throw ServiceOrderDomainException::pendingDiagnoses($summary->getPendingFemaleIds());
        }

        // 2b. When the ones that were with other bulls before got pregnant: it changes the figures.
        $this->conceptionOrigins->apply($order, $dto->conceptionOrigins, $closingDate, (int) $dto->userId);

        // 3. Bulls and the females that would stay with them.
        $activeBullIds = $order->getStatus() === ServiceOrderStatus::APPROVED ? $order->getActiveMaleCaravanIds() : [];
        $movedFemaleIds = [];
        $continueWith = [];
        $scheduleBulls = false;

        if ($activeBullIds !== []) {
            $bullAction = $dto->bullAction
                ?? throw ServiceOrderDomainException::domainError('Indicá qué pasa con los toros que siguen en el lote.');

            if ($bullAction === ServiceClosureBullAction::MOVE_NOW) {
                $this->bullWithdrawal->withdraw(
                    orderId: $orderId,
                    companyId: $dto->companyId,
                    orderCode: $order->getCode(),
                    withdrawalDate: $closingDate,
                    bullDestinations: $dto->bullDestinations,
                    defaultDestinationBatchId: $dto->bullDestinationBatchId,
                    observations: $dto->observations
                );
            } else {
                [$movedFemaleIds, $continueWith] = $this->resolveRemainingFemales($dto, $order, $bullAction, $closingDate);
                $this->serviceOrderRepository->completeActiveBulls($orderId, $closingDate);
                $scheduleBulls = $bullAction === ServiceClosureBullAction::SCHEDULE;
            }
        }

        // Optional: the final empties of each served batch leave it, each batch to its own destination.
        foreach ($dto->emptiesTargets as $servedBatchId => $targetBatchId) {
            $empties = $this->serviceOrderRepository->findNonPregnantFemalesWithBulls(
                $orderId,
                [FemaleReproductiveVerdict::EMPTY->value],
                (int) $servedBatchId
            );
            $movedFemaleIds = array_merge($movedFemaleIds, $this->relocation->relocate(
                $empties,
                $dto->companyId,
                (int) $targetBatchId,
                $closingDate,
                "Vacía confirmada al cierre de la orden {$order->getCode()}"
            ));
        }

        // Optional: one destination for the final empties of every served batch (assistant, dictation).
        if ($dto->emptiesTargetBatchId !== null) {
            $empties = $this->serviceOrderRepository->findNonPregnantFemalesWithBulls(
                $orderId,
                [FemaleReproductiveVerdict::EMPTY->value]
            );
            $movedFemaleIds = array_merge($movedFemaleIds, $this->relocation->relocate(
                $empties,
                $dto->companyId,
                $dto->emptiesTargetBatchId,
                $closingDate,
                "Vacía confirmada al cierre de la orden {$order->getCode()}"
            ));
        }

        // 4. Close.
        $order = $this->loadOrder($dto);
        $completedBy = $this->completionResolver->resolve(
            $dto->companyId,
            $dto->completedByEmployeeId,
            $dto->userId,
            $order->getCompletedByEmployeeId() ?? $order->getEmployeeId()
        );
        $order->closeDiagnosis($closingDate, $dto->observations !== null && trim($dto->observations) !== '' ? "Cierre: {$dto->observations}" : null);
        $order->recordCompletedBy($completedBy);
        // The continuation inherits where the service was: read it before the close ends it.
        $inherited = $continueWith !== [] ? $this->inheritedPlace((int) $order->getId(), $dto->companyId) : null;
        $closed = $this->serviceOrderRepository->save(
            $order,
            (int) $dto->userId,
            $this->closingReason($order, $activeBullIds, $dto->bullAction)
        );

        $continuation = $inherited !== null ? $this->startContinuation($dto, $closed, $activeBullIds, $continueWith, $closingDate, $inherited) : null;
        $transfer = $scheduleBulls ? $this->scheduleBullTransfer($dto, $closed, $activeBullIds) : null;

        // 5. The pregnant ones of the Recría batches.
        $breedingSteps = $this->passToBreeding($dto, $closed, $closingDate);

        return [
            'order' => $closed,
            'continuation_order' => $continuation,
            'transfer_order' => $transfer,
            'moved_female_ids' => array_values(array_unique($movedFemaleIds)),
            'conception_warnings' => $conceptionWarnings,
            'breeding_steps' => $breedingSteps,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws DomainException
     */
    private function passToBreeding(CloseServiceOrderDiagnosisDTO $dto, ServiceOrderEntity $order, string $closingDate): array
    {
        $batchIds = $this->breedingReview->batchIdsForClosing($order);
        $missing = [];
        foreach ($batchIds as $batchId) {
            if (($dto->breedingSteps[$batchId] ?? null)?->answer === null) {
                $name = $this->batchRepository->findById($batchId)?->getName() ?? 'este lote';
                $missing["breeding_steps.{$batchId}.answer"] = ["Decí cómo pasan a Cría las preñadas de {$name}."];
            }
        }
        if ($missing !== []) {
            throw BreedingStepException::many($missing);
        }

        $results = [];
        foreach ($batchIds as $batchId) {
            $results[] = $result = ($this->passToBreeding)(
                $dto->breedingSteps[$batchId],
                $this->breedingReview->batchForClosing($order, $batchId),
                $closingDate,
                $dto->companyId,
                $dto->userId,
                (int) $order->getId()
            );
            $this->serviceOrderRepository->addHistoryNote((int) $order->getId(), $dto->companyId, $dto->userId, $result['message']);
        }

        return $results;
    }

    /**
     * Bulls stay (now or until a scheduled day): the non-pregnant females in the batch leave it
     * now, or go on in service under a continuation order.
     *
     * @return array{0: int[], 1: int[]} moved females, females that continue in service
     *
     * @throws ServiceOrderDomainException
     */
    private function resolveRemainingFemales(
        CloseServiceOrderDiagnosisDTO $dto,
        ServiceOrderEntity $order,
        ServiceClosureBullAction $bullAction,
        string $closingDate
    ): array {
        $remaining = $this->serviceOrderRepository->findNonPregnantFemalesWithBulls((int) $order->getId());
        if ($remaining === []) {
            return [[], []];
        }

        $action = $dto->remainingFemalesAction
            ?? throw ServiceOrderDomainException::domainError(
                count($remaining) . ' vientre(s) no preñado(s) quedarían con los toros: sacalos del lote o seguí el servicio en una orden de continuación.'
            );

        if ($action === ServiceClosureRemainingFemalesAction::CONTINUE_SERVICE) {
            if ($bullAction === ServiceClosureBullAction::SCHEDULE) {
                throw ServiceOrderDomainException::domainError(
                    'Si el servicio continúa con estos toros, su traslado no se programa ahora: se decide al cerrar la orden de continuación.'
                );
            }

            return [[], $remaining];
        }

        $target = $dto->remainingFemalesTargetBatchId
            ?? throw ServiceOrderDomainException::domainError('Elegí el lote al que salen los vientres no preñados.');

        if (in_array($target, $this->serviceOrderRepository->servedBatchIdsOf((int) $order->getId()), true)) {
            throw ServiceOrderDomainException::domainError('El lote de destino de los vientres no preñados no puede ser un lote del servicio.');
        }

        $moved = $this->relocation->relocate(
            $remaining,
            $dto->companyId,
            $target,
            $closingDate,
            "Sale del lote de servicio al cierre de la orden {$order->getCode()} (los toros permanecen)"
        );

        return [$moved, []];
    }

    /**
     * @param int[] $bullIds
     * @param int[] $femaleIds
     */
    private function startContinuation(
        CloseServiceOrderDiagnosisDTO $dto,
        ServiceOrderEntity $parent,
        array $bullIds,
        array $femaleIds,
        string $closingDate,
        array $inherited
    ): ServiceOrderEntity {
        $assignments = array_values(array_filter(
            $parent->getFemaleSireAssignments(),
            static fn (array $a): bool => in_array((int) $a['female_caravan_id'], $femaleIds, true)
                && in_array((int) $a['assigned_male_caravan_id'], $bullIds, true)
        ));

        return ($this->startServiceOrder)(new StartBatchServiceOrderDTO(
            batchId: $inherited['batch_ids'][0] ?? throw ServiceOrderDomainException::domainError('La orden no tiene lotes servidos para continuar.'),
            companyId: $dto->companyId,
            userId: (int) $dto->userId,
            maleCaravanIds: $bullIds,
            selectedFemaleCaravanIds: $femaleIds,
            targetBullRatio: $parent->getTargetBullRatio() ?? 3.0,
            plannedStartDate: $closingDate,
            plannedEndDate: $parent->getPlannedEndDate() !== null && $parent->getPlannedEndDate() > $closingDate
                ? $parent->getPlannedEndDate()
                : null,
            serviceType: $parent->getServiceType(),
            isControlledService: $parent->isControlledService(),
            femaleSireAssignments: $assignments,
            observations: "Continuación de la orden {$parent->getCode()}: los toros siguen con los vientres no preñados.",
            parentServiceOrderId: (int) $parent->getId(),
            employeeId: $parent->getEmployeeId(),
            otherServedBatchIds: array_slice($inherited['batch_ids'], 1),
            place: $inherited['place'],
            unplannedBatchIds: $inherited['unplanned_batch_ids'],
            unplannedFemaleIds: array_values(array_map(
                static fn (array $row): int => (int) $row['female_caravan_id'],
                array_filter($parent->getFemaleExposures(), static fn (array $row): bool => ($row['entry_kind'] ?? null) === ServiceEntryKind::UNPLANNED->value)
            ))
        ));
    }

    /**
     * The batches the parent still served and the place of its bulls.
     *
     * @return array{batch_ids: list<int>, unplanned_batch_ids: list<int>, place: ServicePlaceChoice}
     */
    private function inheritedPlace(int $orderId, int $companyId): array
    {
        $location = $this->places->currentLocationOf($orderId, $companyId);

        $running = $this->places->runningBatchesOf($orderId, $companyId);
        // The continuation starts from a batch chosen for the service, when there is one.
        usort($running, static fn ($a, $b): int => ($a->entryKind === ServiceEntryKind::UNPLANNED) <=> ($b->entryKind === ServiceEntryKind::UNPLANNED));

        return [
            'batch_ids' => array_map(static fn ($row): int => $row->batchId, $running),
            'unplanned_batch_ids' => array_values(array_map(
                static fn ($row): int => $row->batchId,
                array_filter($running, static fn ($row): bool => $row->entryKind === ServiceEntryKind::UNPLANNED)
            )),
            'place' => match (true) {
                $location === null => ServicePlaceChoice::whereTheBatchIs(),
                $location->paddockId === null => ServicePlaceChoice::unregistered(),
                default => ServicePlaceChoice::paddock($location->paddockId),
            },
        ];
    }

    /**
     * @param int[] $bullIds
     *
     * @throws DomainException
     */
    private function scheduleBullTransfer(CloseServiceOrderDiagnosisDTO $dto, ServiceOrderEntity $order, array $bullIds): TransferOrderEntity
    {
        $targetBatchId = $dto->bullDestinationBatchId
            ?? throw ServiceOrderDomainException::domainError('Elegí el lote al que se trasladarán los toros.');
        $date = $dto->scheduledMovementDate
            ?? throw ServiceOrderDomainException::domainError('Indicá la fecha programada del traslado de los toros.');
        if (substr($date, 0, 10) < (string) $order->getDiagnosisCompletedAt()) {
            throw ServiceOrderDomainException::domainError('El traslado programado de los toros no puede ser anterior al cierre de la orden.');
        }

        $target = $this->batchRepository->findById($targetBatchId)
            ?? throw ServiceOrderDomainException::domainError('El lote de destino de los toros no existe.');

        // The bulls never left their batch (Potreros, Fase 2): the transfer starts there.
        $sources = Caravan::withoutGlobalScopes()->where('company_id', $dto->companyId)->whereIn('id', $bullIds)->distinct()->pluck('batch_id')->filter()->values();
        if ($sources->count() !== 1) {
            throw ServiceOrderDomainException::domainError('Los toros están en lotes distintos: programá el traslado de cada lote por separado.');
        }
        $sourceBatchId = (int) $sources->first();
        if ($sourceBatchId === $targetBatchId) {
            throw ServiceOrderDomainException::domainError('Los toros ya están en ese lote: no hace falta programar un traslado.');
        }

        return ($this->createTransferOrder)(new EmitTransferOrderDTO(
            companyId: $dto->companyId,
            requestedByUserId: $dto->userId,
            sourceBatchId: $sourceBatchId,
            destinationActivityId: (int) $target->getActivityId(),
            destinationMode: TransferOrderEntity::MODE_SINGLE,
            movementDate: substr($date, 0, 10),
            responsable: null,
            observations: "Retiro programado de torada al cierre de la orden de servicio {$order->getCode()}",
            destinations: [[
                'key' => 'bulls',
                'label' => $target->getName(),
                'target_batch_id' => $targetBatchId,
                'new_batch_name' => null,
                'new_batch_type_id' => null,
                'is_confined' => null,
            ]],
            animals: array_map(static fn (int $bullId): array => [
                'caravan_id' => $bullId,
                'destination_key' => 'bulls',
            ], $bullIds),
            issue: true
        ));
    }

    /**
     * @param int[] $activeBullIds
     */
    private function closingReason(ServiceOrderEntity $order, array $activeBullIds, ?ServiceClosureBullAction $bullAction): string
    {
        $summary = $order->getDiagnosisSummary($order->getDiagnosisCompletedAt());
        $rate = $order->getFinalPregnancyRate();
        $reason = sprintf(
            'Orden cerrada con su diagnóstico: %d preñadas, %d vacías%s.',
            $summary->getRatedPregnant(),
            $summary->getRatedEmpty(),
            $rate !== null ? sprintf(' (preñez %s%%)', number_format($rate, 1, ',', '.')) : ''
        );
        $unplanned = $summary->getUnplanned();
        if ($unplanned !== null) {
            $reason .= sprintf(' Exposición no planificada: %d preñadas de %d.', $unplanned['pregnant'], $unplanned['total']);
        }

        if ($activeBullIds !== [] && $bullAction !== null) {
            $reason .= ' Toros: ' . mb_strtolower($bullAction->label()) . '.';
        }

        return $reason;
    }

    /**
     * @throws ServiceOrderDomainException
     */
    private function loadOrder(CloseServiceOrderDiagnosisDTO $dto): ServiceOrderEntity
    {
        return $this->serviceOrderRepository->findById($dto->serviceOrderId, $dto->companyId)
            ?? throw ServiceOrderDomainException::domainError('La orden de servicio no existe.');
    }

    /**
     * @throws ServiceOrderDomainException
     */
    private function assertDay(string $date, string $what): string
    {
        $day = substr($date, 0, 10);
        if ($day > date('Y-m-d')) {
            throw ServiceOrderDomainException::domainError("La fecha de {$what} no puede ser futura.");
        }

        return $day;
    }
}
