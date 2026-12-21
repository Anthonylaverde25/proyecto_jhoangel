<?php

declare(strict_types=1);

namespace App\Application\UseCases\Batches;

use App\Application\DTOs\ServiceOrders\StartBatchServiceOrderDTO;
use App\Application\Services\BullPresenceGuard;
use App\Application\Services\LoneBullsTakeover;
use App\Application\Services\PendingTactoFemales;
use App\Application\Services\PostpartumRestReview;
use App\Application\Services\ServiceOrderPlacement;
use App\Application\Services\Insemination\PlannedSemenGuard;
use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\AnimalSex;
use App\Core\Enums\ServiceEntryKind;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Services\BullServiceFitnessPolicy;
use App\Core\Services\ServiceOrderCodeGenerator;
use App\Core\Services\ServiceStartPolicy;
use App\Application\Services\HeiferDestinationApplier;
use App\Application\Services\HeiferDestinationReview;
use App\Application\Services\PlannedOrderAbsorber;
use App\Application\Services\ServicePlaceReview;
use App\Core\Exceptions\ServicePlaceException;
use App\Core\ValueObjects\ServicePlaceChoice;
use App\Models\Caravan;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderFemale;
use App\Models\ServiceOrderHistory;
use App\Models\ServiceOrderBatch;
use App\Models\ServiceOrderMale;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Puts an operational Cría batch into service.
 *
 * The service is an order over one or more batches that share a place, not a batch of its own:
 * the females stay in their batches and the bulls in theirs (the Torada). What they share is the
 * place, recorded once per order (P17, P18). The order keeps the policies (type, bull ratio,
 * window), the exposure window of every female with the batch she was exposed in, and the trace
 * of the campaign.
 *
 * An AI service (semen S-B) starts the same way without bulls: its females are picked one by one,
 * each with the semen planned for her, and no animal moves (IA1-IA4).
 */
final class StartBatchServiceOrderUseCase
{
    public function __construct(
        private readonly IBatchRepository $batchRepository,
        private readonly IServiceOrderRepository $serviceOrderRepository,
        private readonly ICaravanRepository $caravanRepository,
        private readonly ServiceStartPolicy $startPolicy,
        private readonly ServiceOrderCodeGenerator $codeGenerator,
        private readonly BullServiceFitnessPolicy $fitnessPolicy,
        private readonly PlannedSemenGuard $plannedSemenGuard,
        private readonly PendingTactoFemales $pendingTacto,
        private readonly BullPresenceGuard $bullPresence,
        private readonly PostpartumRestReview $postpartumRest,
        private readonly IEmployeeRepository $employees,
        private readonly ServiceOrderPlacement $placement,
        private readonly ServicePlaceReview $placeReview,
        private readonly PlannedOrderAbsorber $plannedOrders,
        private readonly HeiferDestinationReview $heiferReview,
        private readonly HeiferDestinationApplier $heiferDestination,
        private readonly LoneBullsTakeover $loneBulls
    ) {
    }

    /**
     * Everything in one transaction: the females set aside and the batches moved out of the place
     * are undone if the start fails afterwards.
     *
     * @throws ServiceOrderDomainException
     * @throws ServicePlaceException a group of the place review still open (P12)
     */
    public function __invoke(StartBatchServiceOrderDTO $dto): ServiceOrderEntity
    {
        return DB::transaction(fn (): ServiceOrderEntity => $this->start($dto));
    }

    private function start(StartBatchServiceOrderDTO $dto): ServiceOrderEntity
    {
        if ($dto->employeeId !== null && $this->employees->findForCompany($dto->employeeId, $dto->companyId) === null) {
            throw ServiceOrderDomainException::domainError('El responsable seleccionado no pertenece a esta empresa.', 'EMPLOYEE_NOT_FOUND');
        }

        // 1. The batch: own, of Cría or Recría, without another active service.
        $batch = $this->batchRepository->findById($dto->batchId);
        if ($batch === null) {
            throw ServiceOrderDomainException::domainError("El lote con ID {$dto->batchId} no existe.");
        }

        $startingCode = $dto->plannedOrderId !== null
            ? $this->serviceOrderRepository->findById($dto->plannedOrderId, $dto->companyId)?->getCode()
            : null;
        $this->startPolicy->assertBatchCanStartService(
            $batch,
            $this->serviceOrderRepository->findUnclosedOrderOnBatch($dto->batchId),
            $this->entryKindOf($dto, $dto->batchId),
            $startingCode
        );
        // Every other served batch passes the same check.
        foreach ($dto->otherServedBatchIds as $otherId) {
            if ($otherId === $dto->batchId) {
                continue;
            }
            $other = $this->batchRepository->findById($otherId);
            if ($other === null) {
                throw ServiceOrderDomainException::domainError("El lote con ID {$otherId} no existe.");
            }
            $this->startPolicy->assertBatchCanStartService($other, $this->serviceOrderRepository->findUnclosedOrderOnBatch($otherId), $this->entryKindOf($dto, $otherId), $startingCode);
        }

        // 1b. The place where the bulls go out (P12): what stands there is settled by the user's
        // decision per group, carried out now so the females set aside are not exposed. Only bulls
        // loose with the batch expose everyone there: a controlled service or AI picks each female
        // (P24), and a continuation stays where its parent was.
        $servedBatchIds = $dto->servedBatchIds();
        $placePlan = null;
        if (!$dto->picksFemalesIndividually() && $dto->parentServiceOrderId === null) {
            $placePlan = $this->placeReview->settle(
                $servedBatchIds,
                $dto->place ?? ServicePlaceChoice::whereTheBatchIs(),
                $dto->plannedStartDate,
                $dto->companyId,
                $dto->maleCaravanIds,
                $dto->placeDecisions,
                $dto->plannedOrderId
            );
            foreach (array_diff($placePlan->servedBatchIds, $servedBatchIds) as $includedId) {
                $included = $this->batchRepository->findById($includedId)
                    ?? throw ServiceOrderDomainException::domainError("El lote con ID {$includedId} no existe.");
                $this->startPolicy->assertBatchCanStartService($included, $this->serviceOrderRepository->findUnclosedOrderOnBatch($includedId));
            }
            $this->placeReview->carryOut($placePlan, $dto->plannedStartDate, $dto->companyId, $dto->userId);
            $servedBatchIds = $placePlan->servedBatchIds;
        }

        // 2. Exposed females: every female of the served batches in natural service (the owner's
        // breeding exclusion cannot keep a cow away from bulls sharing her paddock), only eligible
        // ones in a controlled service / AI.
        $individually = $dto->picksFemalesIndividually();
        $serviceable = [];
        $excluded = [];
        foreach ($servedBatchIds as $servedId) {
            $inBatch = $this->caravanRepository->findServiceableFemaleIdsInBatch($servedId, $individually);
            // Chosen for the service with nobody to serve: a slip. One with no animals yet waits for
            // them, and whoever enters it later joins the service.
            if ($inBatch === [] && count($servedBatchIds) > 1 && $dto->parentServiceOrderId === null && in_array($servedId, $dto->servedBatchIds(), true)
                && $this->caravanRepository->countByBatch($servedId) > 0) {
                $name = $this->batchRepository->findById($servedId)?->getName() ?? "#{$servedId}";
                throw ServiceOrderDomainException::domainError("El lote '{$name}' no tiene vientres vacíos para servir.");
            }
            array_push($serviceable, ...$inBatch);
            array_push($excluded, ...$this->caravanRepository->findBreedingExcludedFemaleIdsInBatch($servedId));
        }
        $femaleIds = $this->startPolicy->resolveExposedFemales($individually, $serviceable, $dto->selectedFemaleCaravanIds, $excluded);
        // Left with the bulls on purpose: exposed, so the tacto checks them too.
        $acceptedFemaleIds = $placePlan?->acceptedFemaleIds() ?? [];
        $femaleIds = array_values(array_unique([...$femaleIds, ...$acceptedFemaleIds]));
        $unplannedBatchIds = array_values(array_unique([...$dto->unplannedBatchIds, ...($placePlan?->acceptedBatchIds ?? [])]));
        $unplannedFemaleIds = array_values(array_unique([...$dto->unplannedFemaleIds, ...$acceptedFemaleIds]));
        // Picked one by one, she can wait for her verdict. In a natural service she shares the paddock
        // anyway: the sheet warns and the exposure is recorded. A continuation only follows its parent.
        if ($individually && $dto->parentServiceOrderId === null) {
            $pending = $this->pendingTacto->of($femaleIds, $dto->companyId);
            if ($pending !== []) {
                throw ServiceOrderDomainException::domainError(
                    "Tienen el tacto pendiente en otra orden: {$this->pendingTacto->describe($pending)}. Cargá su tacto antes de elegirlas."
                );
            }
        }

        // A cow that would not rest enough after calving before the service ends enters only on the
        // user's word. A continuation only follows the empty females of its parent.
        if ($dto->parentServiceOrderId === null) {
            $this->postpartumRest->assertAccepted(
                $this->postpartumRest->review(
                    $femaleIds,
                    $dto->serviceMethod,
                    $dto->plannedStartDate !== '' ? $dto->plannedStartDate : now()->toDateString(),
                    $dto->plannedEndDate
                ),
                $dto->acceptNotRested
            );
        }

        // 2b. Heifers with another destination: what they are for now. Picked one by one, only theirs.
        $heifers = $placePlan?->heifers ?? [];
        if ($individually && $dto->parentServiceOrderId === null) {
            $heifers = $this->heiferReview->settle($servedBatchIds, $dto->placeDecisions, $dto->plannedStartDate, $dto->companyId, $dto->plannedOrderId, onlyIds: array_map('intval', $femaleIds));
        }

        $plannedSemen = $this->plannedSemenGuard->check($dto->plannedSemen, $femaleIds, $dto->companyId);
        $isInsemination = !$dto->serviceMethod->needsBulls();

        // 3. Bulls: males that pass the admission guard (owner decision + veterinary verdict). An AI
        // service needs none; its repaso bulls join later (IA10).
        $maleCaravanIdsToStart = $isInsemination ? [] : $dto->maleCaravanIds;
        if (!$isInsemination) {
            $this->startPolicy->assertHasBulls($dto->maleCaravanIds);
        }
        $maleCaravans = Caravan::withoutGlobalScopes()
            ->where('company_id', $dto->companyId)
            ->whereIn('id', $maleCaravanIdsToStart)
            ->with('bullHealthEvaluation')
            ->get()
            ->keyBy('id');

        $sanitaryStatusByBull = [];
        foreach ($maleCaravanIdsToStart as $maleId) {
            $bull = $maleCaravans->get($maleId);
            if ($bull === null) {
                throw ServiceOrderDomainException::domainError("El reproductor macho con ID {$maleId} no fue encontrado.");
            }

            $sex = $bull->sex instanceof AnimalSex ? $bull->sex->value : (string) $bull->sex;
            if ($sex !== AnimalSex::MALE->value) {
                throw ServiceOrderDomainException::invalidAnimalSex($maleId, 'male', $sex);
            }

            $sanitaryStatusByBull[$maleId] = $this->fitnessPolicy->assertFit($maleId, $dto->companyId, (string) $bull->identification);
        }

        // 4. No animal may be in another active service, but the bulls an ended service left alone
        // in a paddock: the new order takes them and the old one's torada is withdrawn that day.
        $takenOver = $this->loneBulls->takeable($maleCaravanIdsToStart, $dto->companyId);
        $conflicts = array_values(array_diff(
            $this->serviceOrderRepository->findActiveOrdersByCaravans(array_merge($femaleIds, $maleCaravanIdsToStart), $dto->companyId),
            array_keys($takenOver)
        ));
        if ($conflicts !== []) {
            throw ServiceOrderDomainException::activeOrderConflict('caravan', (int) reset($conflicts));
        }
        $this->loneBulls->assertCanTakeOn($takenOver, $dto->plannedStartDate, $dto->companyId);

        // 5. Nor, on the start day, in another batch: a back-dated start must not overlap a stay
        // already recorded in another order, nor land before the bull's last movement. A bull taken
        // over is handed over that very day.
        foreach ($maleCaravans as $bull) {
            if (isset($takenOver[(int) $bull->id])) {
                continue;
            }
            $this->bullPresence->assertCanJoinOn((int) $bull->id, (string) $bull->identification, $dto->plannedStartDate, $dto->companyId);
        }

        $femaleCaravans = Caravan::withoutGlobalScopes()
            ->whereIn('id', $femaleIds)
            ->with(['currentWeight', 'currentBodyCondition', 'femaleDetail'])
            ->get();

        try {
            $orderId = DB::transaction(function () use ($dto, $batch, $femaleCaravans, $maleCaravans, $sanitaryStatusByBull, $plannedSemen, $isInsemination, $maleCaravanIdsToStart, $servedBatchIds, $placePlan, $unplannedBatchIds, $unplannedFemaleIds, $heifers, $takenOver): int {
                $attributes = [
                    'status'                => ServiceOrderStatus::APPROVED->value,
                    'service_type'          => $dto->serviceType,
                    'service_method'        => $dto->serviceMethod->value,
                    'is_controlled_service' => $dto->isControlledService,
                    'target_bull_ratio'     => $dto->targetBullRatio,
                    'actual_start_date'     => $dto->plannedStartDate,
                    'planned_end_date'      => $dto->plannedEndDate,
                    'approved_by_user_id'   => $dto->userId,
                    'approved_at'           => now(),
                    'executed_at'           => now(),
                    'observations'          => $dto->observations,
                ];

                $order = $dto->plannedOrderId !== null
                    ? $this->startPlannedOrder($dto, $attributes)
                    : ServiceOrder::create($attributes + [
                        'company_id'              => $dto->companyId,
                        'parent_service_order_id' => $dto->parentServiceOrderId,
                        'code'                    => $this->codeGenerator->next($dto->companyId, $dto->plannedStartDate),
                        'planned_start_date'      => $dto->plannedStartDate,
                        'requested_by_user_id'    => $dto->userId,
                        'employee_id'             => $dto->employeeId,
                    ]);

                // The lone bulls change order the start day: the old one keeps their days and goes on to its tacto.
                if ($takenOver !== []) {
                    $this->loneBulls->handOver($takenOver, $dto->plannedStartDate, (string) $order->code, $dto->companyId, $dto->userId);
                }

                $sireByFemale = [];
                if ($dto->isControlledService) {
                    foreach ($dto->femaleSireAssignments as $assignment) {
                        $sireByFemale[(int) ($assignment['female_caravan_id'] ?? 0)] = (int) ($assignment['assigned_male_caravan_id'] ?? 0);
                    }
                }

                foreach ($femaleCaravans as $female) {
                    ServiceOrderFemale::create([
                        'company_id'               => $dto->companyId,
                        'service_order_id'         => $order->id,
                        'female_caravan_id'        => $female->id,
                        'assigned_male_caravan_id' => $sireByFemale[(int) $female->id] ?? null,
                        'planned_semen_item_id'    => $plannedSemen[(int) $female->id] ?? null,
                        'snapshot_entry_weight'    => $female->currentWeight?->weight ?? $female->entry_weight,
                        'snapshot_body_condition'  => $female->currentBodyCondition?->score ?? $female->femaleDetail?->body_condition,
                        'reproductive_status'      => 'UNCHECKED',
                        'exposed_from'             => $dto->plannedStartDate,
                        'exposed_batch_id'         => $female->batch_id,
                        'entry_kind'               => (in_array((int) $female->id, $unplannedFemaleIds, true)
                            ? ServiceEntryKind::UNPLANNED
                            : ServiceEntryKind::CHOSEN)->value,
                    ]);
                }

                foreach ($maleCaravans as $bull) {
                    ServiceOrderMale::create([
                        'company_id'                     => $dto->companyId,
                        'service_order_id'               => $order->id,
                        'male_caravan_id'                => $bull->id,
                        'joined_at'                      => $dto->plannedStartDate,
                        'snapshot_scrotal_circumference' => $bull->bullHealthEvaluation?->scrotal_circumference_cm,
                        'sanitary_status_at_entry'       => $sanitaryStatusByBull[(int) $bull->id]?->value,
                        'service_capacity'               => 'HIGH',
                        'status'                         => 'ACTIVE',
                    ]);
                }

                // The bulls stay in their batch; the order records the batches it serves and where.
                $this->placement->place(
                    (int) $order->id,
                    $dto->companyId,
                    array_values(array_unique([...$servedBatchIds, ...($placePlan?->acceptedBatchIds ?? [])])),
                    $dto->plannedStartDate,
                    !$isInsemination,
                    $dto->place ?? ServicePlaceChoice::whereTheBatchIs(),
                    $dto->userId,
                    $unplannedBatchIds
                );
                $this->placement->bullsWentOut($maleCaravanIdsToStart, $dto->companyId);
                if ($placePlan !== null) {
                    $this->placeReview->recordAccepted($placePlan, (int) $order->id, $dto->companyId, $dto->userId);
                }

                ServiceOrderHistory::create([
                    'company_id'       => $dto->companyId,
                    'service_order_id' => $order->id,
                    'action_user_id'   => $dto->userId,
                    'from_status'      => $dto->plannedOrderId !== null ? ServiceOrderStatus::PLANNED->value : ServiceOrderStatus::DRAFT->value,
                    'to_status'        => ServiceOrderStatus::APPROVED->value,
                    'action_reason'    => $isInsemination
                        ? "Servicio de IA iniciado sobre el lote '{$batch->getName()}'"
                        : "Servicio iniciado sobre el lote '{$batch->getName()}'",
                ]);

                $this->heiferDestination->apply((int) $order->id, $heifers, $dto->plannedStartDate, $dto->companyId, $dto->userId);

                // H1: a batch that enters this service gives its own planned one up (that order is
                // cancelled, or loses the batch); one left with the bulls without planning it keeps
                // its plan. The bulls are the ones picked here.
                if (!$dto->picksFemalesIndividually()) {
                    $running = $this->serviceOrderRepository->findById((int) $order->id, $dto->companyId);
                    $joining = array_values(array_diff($servedBatchIds, $unplannedBatchIds));
                    foreach ($running !== null ? $joining : [] as $servedId) {
                        $name = $this->batchRepository->findById($servedId)?->getName() ?? "#{$servedId}";
                        $this->plannedOrders->absorb($servedId, $name, $running, $joining, $dto->plannedStartDate, $dto->companyId, $dto->userId);
                    }
                }

                return (int) $order->id;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Any other unique violation is a real failure and must not pass for this one.
            if (!self::isOneActivePerBatchViolation($e)) {
                throw $e;
            }

            // Two requests raced past the domain check: the one-active-service-per-batch index won.
            throw ServiceOrderDomainException::domainError(
                "El lote '{$batch->getName()}' ya tiene un servicio activo en curso."
            );
        }

        $order = $this->serviceOrderRepository->findById($orderId, $dto->companyId);
        if ($order === null) {
            throw ServiceOrderDomainException::domainError('Error al recuperar la orden de servicio creada.');
        }

        return $order;
    }

    /** Chosen by the user, unless it continues an order where it was only left with the bulls. */
    private function entryKindOf(StartBatchServiceOrderDTO $dto, int $batchId): ServiceEntryKind
    {
        return in_array($batchId, $dto->unplannedBatchIds, true) ? ServiceEntryKind::UNPLANNED : ServiceEntryKind::CHOSEN;
    }

    /**
     * The planned order keeps its code and planned date; its animals are written again, as they
     * stand on the day it starts.
     *
     * @param array<string, mixed> $attributes
     */
    private function startPlannedOrder(StartBatchServiceOrderDTO $dto, array $attributes): ServiceOrder
    {
        $order = ServiceOrder::withoutGlobalScopes()
            ->where('company_id', $dto->companyId)
            ->where('status', ServiceOrderStatus::PLANNED->value)
            ->lockForUpdate()
            ->find($dto->plannedOrderId);
        if ($order === null) {
            throw ServiceOrderDomainException::domainError('La orden planificada ya no está disponible para iniciar.');
        }

        ServiceOrderFemale::withoutGlobalScopes()->where('service_order_id', $order->id)->delete();
        ServiceOrderMale::withoutGlobalScopes()->where('service_order_id', $order->id)->delete();
        ServiceOrderBatch::withoutGlobalScopes()->where('service_order_id', $order->id)->whereNull('served_from')->delete();
        $order->update($attributes);

        return $order;
    }

    /**
     * The "one running service per batch" guard over service_order_batches (P17): named in MySQL,
     * reported by column in SQLite (partial index over `batch_id`).
     */
    private static function isOneActivePerBatchViolation(UniqueConstraintViolationException $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'uq_sob_one_running_per_batch')
            || str_contains($message, 'service_order_batches.batch_id');
    }
}
