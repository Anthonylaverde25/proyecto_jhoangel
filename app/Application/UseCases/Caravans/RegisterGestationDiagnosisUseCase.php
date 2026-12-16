<?php

declare(strict_types=1);

namespace App\Application\UseCases\Caravans;

use App\Application\DTOs\GestationDiagnosisResult;
use App\Application\DTOs\RegisterGestationDiagnosisDTO;
use App\Application\Services\CaravanBatchRelocation;
use App\Application\Services\OtherOrdersTacto;
use App\Core\Entities\CaravanEntity;
use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\AnimalCategory;
use App\Core\Enums\FemaleReproductiveVerdict;
use App\Core\Enums\GestationStage;
use App\Core\Enums\ServiceOrderIncidentType;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\EmptyWhileExposedException;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\IServiceOrderIncidentRepository;
use App\Core\Interfaces\IServiceOrderInseminationRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Services\ConceptionOriginCheck;
use App\Core\Services\DiagnosedConceptionCheck;
use App\Core\ValueObjects\ConceptionOutsideService;
use App\Core\ValueObjects\FemaleReproductiveDetails;
use App\Core\ValueObjects\OtherServiceExposure;
use App\Core\ValueObjects\SireEntry;
use Illuminate\Support\Facades\DB;

/**
 * Registers the pregnancy diagnosis of a female for a service order.
 *
 * The verdict goes to the round of its day (created with the first verdict of that day) and
 * becomes the current one of the female; the previous verdict stays in the history. Stage and
 * months are what was declared: nothing is defaulted.
 *
 * Declared months that place the conception outside the female's service are recorded anyway: the
 * order gets an open incident, the row carries the warning, and the order's bull is not confirmed
 * as the sire (she may have come pregnant). A later tacto that fits settles the incident.
 *
 * A female that was with the bulls of two orders is checked once, in her service: both groups of
 * bulls are possible sires, months that fit either are not a warning, and the other order is told.
 */
final class RegisterGestationDiagnosisUseCase
{
    public function __construct(
        private readonly ICaravanRepository $caravanRepository,
        private readonly IServiceOrderRepository $serviceOrderRepository,
        private readonly IServiceOrderIncidentRepository $incidentRepository,
        private readonly IBatchRepository $batchRepository,
        private readonly CaravanBatchRelocation $relocation,
        private readonly IServiceOrderInseminationRepository $inseminations,
        private readonly OtherOrdersTacto $otherOrders
    ) {
    }

    /**
     * @throws DomainException
     */
    public function __invoke(RegisterGestationDiagnosisDTO $dto, int $companyId): GestationDiagnosisResult
    {
        return DB::transaction(fn (): GestationDiagnosisResult => $this->register($dto, $companyId));
    }

    /**
     * @throws DomainException
     */
    private function register(RegisterGestationDiagnosisDTO $dto, int $companyId): GestationDiagnosisResult
    {
        $caravan = $this->caravanRepository->findById($dto->caravanId);
        if ($caravan === null) {
            throw new DomainException('Caravan not found.');
        }

        if ($caravan->getCompanyId() !== $companyId) {
            throw new DomainException('Caravan does not belong to the active company.');
        }

        $serviceOrder = $this->serviceOrderRepository->findById($dto->serviceOrderId, $companyId);
        if ($serviceOrder === null) {
            throw new DomainException('Service order not found.');
        }

        $this->assertOrderAcceptsDiagnosis($serviceOrder);

        $current = $this->serviceOrderRepository->findFemaleVerdict($dto->serviceOrderId, $dto->caravanId);
        if ($current === null) {
            throw new DomainException('This caravan does not belong to the selected service order.');
        }

        $identification = $caravan->getIdentification()->getValue();
        if ($current['reproductive_status'] === FemaleReproductiveVerdict::EXITED->value) {
            throw new DomainException("{$identification} salió de la orden (muerte o venta): no se diagnostica.");
        }

        // AI without repaso (semen S-B, IA12): nobody served a female never inseminated.
        if ($serviceOrder->isInsemination() && !$serviceOrder->hadRepasoBulls() && !$this->wasInseminated($serviceOrder, $dto->caravanId)) {
            throw new DomainException("{$identification} no tiene inseminación registrada en la orden {$serviceOrder->getCode()}: cargala antes del tacto.");
        }

        $this->assertKeepsCurrentGestation($serviceOrder, $caravan, $identification);

        $diagnosisDate = $this->resolveDiagnosisDate($dto->diagnosisDate, $serviceOrder);
        $others = $this->otherOrders->exposuresOf($dto->caravanId, $serviceOrder, $diagnosisDate);
        $this->otherOrders->assertBelongsHere($dto->caravanId, $identification, $serviceOrder, $others);
        if (!$dto->isPregnant) {
            $this->assertEmptyCanBeFinal($dto, $serviceOrder, $caravan, $identification, $diagnosisDate);
        }
        $roundId = $this->serviceOrderRepository->findOrCreateDiagnosisRound($dto->serviceOrderId, $companyId, $diagnosisDate);
        $category = $caravan->getReproductiveDetails()?->getArrivalCategory() ?? AnimalCategory::VACA;

        if ($dto->isPregnant) {
            $result = $this->registerPregnant($dto, $companyId, $caravan, $serviceOrder, $roundId, $diagnosisDate, $category, $others);
        } else {
            $result = new GestationDiagnosisResult($this->registerEmpty($dto, $companyId, $caravan, $roundId, $diagnosisDate, $category));
            // Leaving the batch now ends her days with the bulls: read again what is over.
            $others = $this->otherOrders->exposuresOf($dto->caravanId, $serviceOrder, $diagnosisDate);
        }
        $this->otherOrders->markChecked($serviceOrder, $dto->caravanId, $dto->isPregnant, $others, $diagnosisDate, $dto->userId);

        return $result;
    }

    /** @param list<OtherServiceExposure> $others */
    private function registerPregnant(
        RegisterGestationDiagnosisDTO $dto,
        int $companyId,
        CaravanEntity $caravan,
        ServiceOrderEntity $serviceOrder,
        int $roundId,
        string $diagnosisDate,
        AnimalCategory $category,
        array $others
    ): GestationDiagnosisResult {
        [$stage, $months] = $this->resolveGestationDetails($dto->gestationStage, $dto->gestationMonths);
        $previousVerdict = $this->serviceOrderRepository->findLatestDiagnosedVerdict($dto->serviceOrderId, $dto->caravanId);
        $caravan->recordFemaleDetails(new FemaleReproductiveDetails(false, $category));
        $outside = $this->checkConception($serviceOrder, $dto->caravanId, $diagnosisDate, $months, $others);

        $activeGestation = $caravan->getActiveGestation();
        if ($activeGestation !== null && $activeGestation->getServiceOrderId() === $dto->serviceOrderId) {
            // A re-check of the same pregnancy: it keeps its sires and states its stage again.
            $activeGestation->restage($stage, $months);
            $this->settleSoleSire($caravan, $serviceOrder, $outside, $months !== null, $others !== []);
        } else {
            $caravan->startNewGestation($diagnosisDate, $stage, $months, $dto->serviceOrderId);
            $this->assignSires($caravan, $serviceOrder, $others, confirmSoleBull: $outside === null);
        }

        $saved = $this->caravanRepository->save($caravan);

        $this->serviceOrderRepository->recordFemaleVerdict(
            orderId: $dto->serviceOrderId,
            companyId: $companyId,
            femaleId: $dto->caravanId,
            roundId: $roundId,
            verdict: FemaleReproductiveVerdict::PREGNANT,
            diagnosedAt: $diagnosisDate,
            userId: $dto->userId,
            gestationId: $saved->getActiveGestation()?->getId(),
            gestationStage: $stage?->value,
            gestationMonths: $months
        );

        // Found empty before, moved out of the service batch, pregnant now: recorded, and reported.
        if ($previousVerdict === FemaleReproductiveVerdict::EMPTY
            && !in_array($saved->getBatchId(), $this->serviceOrderRepository->servedBatchIdsOf((int) $serviceOrder->getId()), true)) {
            $this->raisePregnantOutsideServiceBatch($dto, $companyId, $saved, $serviceOrder, $diagnosisDate);
        }

        if ($months !== null) {
            $this->syncConceptionIncident($dto, $companyId, $saved, $diagnosisDate, $outside);
        }

        return new GestationDiagnosisResult($saved, $outside);
    }

    /**
     * Only declared months are checked: a stage alone is not a figure to hold against the service.
     * Months that fit her earlier days with other bulls are asked about at the closing instead.
     *
     * @param list<OtherServiceExposure> $others
     */
    private function checkConception(ServiceOrderEntity $serviceOrder, int $femaleId, string $diagnosisDate, ?float $months, array $others): ?ConceptionOutsideService
    {
        if ($months === null) {
            return null;
        }

        $window = $serviceOrder->getServiceWindowFor($femaleId, $diagnosisDate);

        if ($window === null || ConceptionOriginCheck::earlierThatFits($diagnosisDate, $months, $window, self::before($window['from'], $others)) !== null) {
            return null;
        }

        return DiagnosedConceptionCheck::evaluate($diagnosisDate, $months, $window);
    }

    /**
     * @param list<OtherServiceExposure> $others
     * @return list<OtherServiceExposure>
     */
    private static function before(string $day, array $others): array
    {
        return array_values(array_filter($others, static fn (OtherServiceExposure $other): bool => $other->from < $day));
    }

    /**
     * A re-check with months decides the sire again: outside the service nobody is confirmed;
     * inside it, the sole bull of the order is (as at a first tacto).
     */
    private function settleSoleSire(CaravanEntity $caravan, ServiceOrderEntity $serviceOrder, ?ConceptionOutsideService $outside, bool $hasMonths, bool $hadOtherBulls): void
    {
        $gestation = $caravan->getActiveGestation();
        if ($gestation === null || !$hasMonths) {
            return;
        }

        if ($outside !== null) {
            $gestation->unconfirmSires();

            return;
        }

        // With other bulls behind her, one possible sire is one only when the list has nobody else.
        if ($hadOtherBulls && count($gestation->getSires()) !== 1) {
            return;
        }

        $soleBullId = $serviceOrder->getSoleBullId();
        if ($soleBullId !== null && $gestation->getConfirmedSire() === null) {
            foreach ($gestation->getSires() as $sire) {
                if ($sire->getSireId() === $soleBullId) {
                    $gestation->confirmSire($soleBullId);
                    break;
                }
            }

            return;
        }

        // AI without repaso and a single candidate sire: confirm once months return inside the service.
        if ($serviceOrder->isInsemination() && !$serviceOrder->hadRepasoBulls() && $gestation->getConfirmedSire() === null && count($gestation->getSires()) === 1) {
            $sole = $gestation->getSires()[0];
            if ($sole->getSireId() !== null) {
                $gestation->confirmSire($sole->getSireId());
            } elseif ($sole->getSemenSireId() !== null) {
                $gestation->confirmSemenSire($sole->getSemenSireId());
            }
        }
    }

    /**
     * One open incident per female: raised when the months fall outside, settled by a later tacto
     * whose months fit.
     */
    private function syncConceptionIncident(
        RegisterGestationDiagnosisDTO $dto,
        int $companyId,
        CaravanEntity $caravan,
        string $diagnosisDate,
        ?ConceptionOutsideService $outside
    ): void {
        $open = array_values(array_filter(
            $this->incidentRepository->listByOrder($dto->serviceOrderId),
            static fn (array $incident): bool => $incident['type'] === ServiceOrderIncidentType::CONCEPTION_OUTSIDE_SERVICE->value
                && (int) $incident['female_caravan_id'] === $dto->caravanId
                && $incident['status'] === 'OPEN'
        ));

        if ($outside === null) {
            foreach ($open as $incident) {
                $this->incidentRepository->resolve(
                    (int) $incident['id'],
                    'Tacto del ' . date('d/m/Y', (int) strtotime($diagnosisDate)) . ': los meses declarados entran en el servicio.',
                    $dto->userId
                );
            }

            return;
        }

        if ($open !== []) {
            return;
        }

        $this->incidentRepository->raise(
            companyId: $companyId,
            serviceOrderId: $dto->serviceOrderId,
            femaleCaravanId: $dto->caravanId,
            type: ServiceOrderIncidentType::CONCEPTION_OUTSIDE_SERVICE,
            detail: GestationDiagnosisResult::message($caravan->getIdentification()->getValue(), $outside),
            metadata: [
                'diagnosis_date' => $diagnosisDate,
                'declared_months' => $outside->declaredMonths,
                'direction' => $outside->direction,
                'days' => $outside->days,
                'implied_conception_date' => $outside->impliedConceptionDate,
                'boundary_date' => $outside->boundaryDate,
            ],
            raisedByUserId: $dto->userId
        );
    }

    private function registerEmpty(
        RegisterGestationDiagnosisDTO $dto,
        int $companyId,
        CaravanEntity $caravan,
        int $roundId,
        string $diagnosisDate,
        AnimalCategory $category
    ): CaravanEntity {
        $caravan->recordFemaleDetails(new FemaleReproductiveDetails(true, $category));

        $activeGestation = $caravan->getActiveGestation();
        if ($activeGestation !== null) {
            $activeGestation->closeGestation(
                success: false,
                endDate: $diagnosisDate,
                notes: 'Marked empty via gestation diagnosis'
            );
        }

        $saved = $this->caravanRepository->save($caravan);

        $this->serviceOrderRepository->recordFemaleVerdict(
            orderId: $dto->serviceOrderId,
            companyId: $companyId,
            femaleId: $dto->caravanId,
            roundId: $roundId,
            verdict: FemaleReproductiveVerdict::EMPTY,
            diagnosedAt: $diagnosisDate,
            userId: $dto->userId
        );

        if ($dto->emptyDestinationBatchId !== null && $dto->emptyDestinationBatchId !== $saved->getBatchId()) {
            // Leaving the service batch at the chute ends her exposure that day, which is what
            // makes the empty verdict final.
            $this->relocation->relocate(
                [$dto->caravanId],
                $companyId,
                $dto->emptyDestinationBatchId,
                $diagnosisDate,
                "Relocated to Batch ID: {$dto->emptyDestinationBatchId} after empty pregnancy diagnosis (from Batch ID: {$saved->getBatchId()})"
            );

            return $this->caravanRepository->findById($dto->caravanId) ?? $saved;
        }

        return $saved;
    }

    /**
     * An empty is a verdict only once she can no longer get pregnant in this order: the bulls left
     * (her exposure ended on or before the round) or she leaves the service batch now, which ends
     * her exposure that day. While she stays with the bulls it is refused, except when the order is
     * being closed, which decides where she goes. Under AI without repaso the straws are her only
     * exposure and EmptyVerdictValidity decides (IA11).
     *
     * @throws DomainException
     */
    private function assertEmptyCanBeFinal(
        RegisterGestationDiagnosisDTO $dto,
        ServiceOrderEntity $serviceOrder,
        CaravanEntity $caravan,
        string $identification,
        string $diagnosisDate
    ): void {
        $leaves = $dto->emptyDestinationBatchId !== null && $dto->emptyDestinationBatchId !== $caravan->getBatchId();
        if ($leaves) {
            $target = $this->batchRepository->findById($dto->emptyDestinationBatchId);
            if ($target === null || !$target->isActive() || $target->isSystem()) {
                throw new DomainException("{$identification}: el lote al que sale no existe o no está activo.");
            }

            return;
        }

        // Closing the order decides where the non-pregnant go; under AI without repaso the straws decide (IA11).
        if ($dto->atClosing || ($serviceOrder->isInsemination() && !$serviceOrder->hadRepasoBulls())) {
            return;
        }

        foreach ($serviceOrder->getFemaleExposures() as $exposure) {
            if ((int) $exposure['female_caravan_id'] !== $dto->caravanId) {
                continue;
            }
            $until = $exposure['exposed_until'] ?? null;
            if ($until === null || $diagnosisDate < substr((string) $until, 0, 10)) {
                throw EmptyWhileExposedException::for($identification);
            }

            return;
        }
    }

    private function wasInseminated(ServiceOrderEntity $serviceOrder, int $femaleId): bool
    {
        foreach ($serviceOrder->getFemaleExposures() as $female) {
            if ((int) $female['female_caravan_id'] === $femaleId) {
                return ($female['last_insemination_on'] ?? null) !== null;
            }
        }

        return false;
    }

    /**
     * The bulls that were with her (and live semen sires on AI orders) become candidate sires, the
     * ones of other orders she was with too. The sire is confirmed at the chute only when there was
     * a single candidate all along (one natural bull, or one semen sire without repaso) and the
     * months fit; otherwise paternity is settled later, on the calf.
     *
     * @param list<OtherServiceExposure> $others
     */
    private function assignSires(CaravanEntity $caravan, ServiceOrderEntity $serviceOrder, array $others, bool $confirmSoleBull): void
    {
        $activeGestation = $caravan->getActiveGestation();
        if ($activeGestation === null) {
            return;
        }

        $femaleId = (int) $caravan->getId();
        $entries = $this->sireEntriesOf($serviceOrder, $femaleId);
        foreach ($others as $other) {
            $order = $this->serviceOrderRepository->findById($other->orderId, $serviceOrder->getCompanyId());
            $entries += $order !== null ? $this->sireEntriesOf($order, $femaleId) : [];
        }

        $alone = count($entries) === 1;
        $soleBullId = $serviceOrder->getSoleBullId();
        foreach ($entries as $entry) {
            $confirmed = $confirmSoleBull && ($serviceOrder->isInsemination()
                ? $alone && !$serviceOrder->hadRepasoBulls()
                : $entry->getSireId() !== null && $entry->getSireId() === $soleBullId && ($others === [] || $alone));
            $activeGestation->addSire(new SireEntry($entry->getSireId(), $entry->getSireIdentification(), $confirmed, $entry->getSemenSireId()));
        }
    }

    /** @return array<string, SireEntry> who could have sired her pregnancy in that order, by key */
    private function sireEntriesOf(ServiceOrderEntity $order, int $femaleId): array
    {
        $entries = [];
        if ($order->isInsemination()) {
            foreach ($this->inseminations->liveSiresByOrder((int) $order->getId(), $order->getCompanyId())[$femaleId] ?? [] as $ins) {
                $entry = $ins['caravan_id'] !== null
                    ? new SireEntry((int) $ins['caravan_id'], (string) ($ins['caravan_identification'] ?? $ins['sire_name']), false)
                    : new SireEntry(null, $ins['sire_name'], false, (int) $ins['semen_sire_id']);
                $entries[$entry->key()] = $entry;
            }
        }
        foreach ($order->getSireCandidateIdsFor($femaleId) as $maleId) {
            $entry = new SireEntry($maleId, '', false);
            $entries[$entry->key()] = $entry;
        }

        return $entries;
    }

    private function raisePregnantOutsideServiceBatch(
        RegisterGestationDiagnosisDTO $dto,
        int $companyId,
        CaravanEntity $caravan,
        ServiceOrderEntity $serviceOrder,
        string $diagnosisDate
    ): void {
        $batchId = $caravan->getBatchId();
        $batchName = $batchId !== null ? $this->batchRepository->findById($batchId)?->getName() : null;
        $identification = $caravan->getIdentification()->getValue();
        $where = $batchName !== null ? "el lote '{$batchName}'" : 'ningún lote';

        $this->incidentRepository->raise(
            companyId: $companyId,
            serviceOrderId: $dto->serviceOrderId,
            femaleCaravanId: $dto->caravanId,
            type: ServiceOrderIncidentType::PREGNANT_OUTSIDE_SERVICE_BATCH,
            detail: "{$identification} se diagnosticó preñada el " . date('d/m/Y', (int) strtotime($diagnosisDate))
                . " y está en {$where}, fuera del lote de servicio, adonde se la movió tras un diagnóstico de vacía.",
            metadata: [
                'diagnosis_date' => $diagnosisDate,
                'current_batch_id' => $batchId,
                'service_batch_ids' => $this->serviceOrderRepository->servedBatchIdsOf((int) $serviceOrder->getId()),
            ],
            raisedByUserId: $dto->userId
        );
    }

    /**
     * A tacto never ends a pregnancy of another order, whatever its verdict: a typing slip must not
     * erase one. The loss is a fact of its own, and once it is registered the tacto loads.
     *
     * @throws DomainException
     */
    private function assertKeepsCurrentGestation(ServiceOrderEntity $serviceOrder, CaravanEntity $caravan, string $identification): void
    {
        $current = $caravan->getActiveGestation();
        $currentOrderId = $current?->getServiceOrderId();
        if ($current === null || $currentOrderId === $serviceOrder->getId()) {
            return;
        }

        $where = $currentOrderId !== null ? $this->serviceOrderRepository->findById($currentOrderId, $serviceOrder->getCompanyId())?->getCode() : null;

        throw new DomainException(
            "{$identification} tiene una preñez vigente" . ($where !== null ? " de la orden {$where}" : '') . ': este tacto no la reemplaza. Si la perdió, registrá la pérdida primero.'
        );
    }

    private function assertOrderAcceptsDiagnosis(ServiceOrderEntity $serviceOrder): void
    {
        if ($serviceOrder->acceptsDiagnosis()) {
            return;
        }

        if ($serviceOrder->getStatus() === ServiceOrderStatus::SUCCESS) {
            throw new DomainException(
                "La orden {$serviceOrder->getCode()} ya está cerrada con su diagnóstico. Una pérdida posterior se registra como pérdida de gestación."
            );
        }

        throw new DomainException("La orden {$serviceOrder->getCode()} no está en servicio: no admite diagnósticos.");
    }

    /**
     * The round day: today by default, never in the future nor before the service started.
     *
     * @throws DomainException
     */
    private function resolveDiagnosisDate(?string $date, ServiceOrderEntity $serviceOrder): string
    {
        $day = substr($date ?? date('Y-m-d'), 0, 10);

        if ($day > date('Y-m-d')) {
            throw new DomainException('La fecha de la ronda de diagnóstico no puede ser futura.');
        }

        $start = $serviceOrder->getActualStartDate();
        if ($start !== null && $day < substr($start, 0, 10)) {
            throw new DomainException('La fecha de la ronda de diagnóstico es anterior al inicio del servicio.');
        }

        return $day;
    }

    /**
     * Months (a scan) determine the stage; a stage alone keeps no months; nothing declared
     * leaves both null.
     *
     * @return array{0: ?GestationStage, 1: ?float}
     */
    private function resolveGestationDetails(?string $stage, ?float $months): array
    {
        if ($months !== null) {
            return [GestationStage::fromMonths($months), $months];
        }

        if ($stage !== null && $stage !== '') {
            return [GestationStage::from($stage), null];
        }

        return [null, null];
    }
}
