<?php

declare(strict_types=1);

namespace App\Application\UseCases\Caravans;

use App\Application\DTOs\Caravans\CaravanDatasheetDTO;
use App\Core\Access\Permission;
use App\Core\Entities\CaravanEntity;
use App\Core\Enums\AnimalSex;
use App\Core\Enums\ReproductiveStatus;
use App\Core\Interfaces\IAccessControl;
use App\Core\Interfaces\ICaravanDatasheetReader;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\ICompanyContext;
use App\Core\Interfaces\ICompanyRepository;
use App\Core\Interfaces\IReproductiveHistoryReader;
use DateTimeImmutable;

/**
 * Consolidates a complete, company-scoped and permission-aware technical datasheet for a caravan.
 */
final class GetCaravanDatasheetUseCase
{
    public function __construct(
        private readonly ICompanyContext $companyContext,
        private readonly ICompanyRepository $companyRepository,
        private readonly ICaravanRepository $caravanRepository,
        private readonly IAccessControl $accessControl,
        private readonly ICaravanDatasheetReader $datasheetReader,
        private readonly IReproductiveHistoryReader $reproductiveHistory,
    ) {}

    public function __invoke(int $caravanId): ?CaravanDatasheetDTO
    {
        $companyId = $this->companyContext->getCompanyId();
        if ($companyId === null || $companyId <= 0) {
            return null;
        }

        $caravan = $this->caravanRepository->findById($caravanId);
        if ($caravan === null || $caravan->getCompanyId() !== $companyId) {
            return null;
        }

        $company = $this->companyRepository->findById($companyId);
        if ($company === null) {
            return null;
        }

        $canViewWeights = $this->accessControl->can(Permission::HERD_WEIGHINGS_VIEW);
        $canViewHealth = $this->accessControl->can(Permission::HEALTH_EVALUATIONS_VIEW);
        $canViewBreeding = $this->accessControl->can(
            Permission::BREEDING_SERVICES_VIEW,
            Permission::BREEDING_DIAGNOSIS_VIEW,
            Permission::BREEDING_BIRTHS_VIEW,
            Permission::BREEDING_WEANING_VIEW
        );

        $lineage = $caravan->getLineage();
        $sections = $this->datasheetReader->readSections(
            caravanId: $caravanId,
            companyId: $companyId,
            motherId: $lineage?->getMotherId(),
            fatherId: $lineage?->getFatherId(),
            canViewWeights: $canViewWeights,
            canViewHealth: $canViewHealth,
            canViewBreeding: $canViewBreeding,
        );

        return new CaravanDatasheetDTO(
            generatedAt: (new DateTimeImmutable)->format(DATE_ATOM),
            company: [
                'id' => (int) $company->getId(),
                'name' => $company->getName(),
                'cuit' => $company->getCuit(),
                'renspa' => $company->getRenspa(),
            ],
            permissions: [
                'can_view_weights' => $canViewWeights,
                'can_view_health' => $canViewHealth,
                'can_view_breeding' => $canViewBreeding,
            ],
            animal: $this->buildAnimalSection($caravan),
            weights: $this->buildWeightsSection($caravan, $canViewWeights, $sections['weights']),
            reproduction: $this->buildReproductionSection(
                $caravan,
                $canViewBreeding,
                $sections['gestations_history'],
                $sections['bull_evaluations'],
                $canViewBreeding && $caravan->getSex() === AnimalSex::FEMALE ? $this->reproductiveHistory->forCaravan($caravanId, $companyId) : []
            ),
            health: [
                'allowed' => $canViewHealth,
                'body_conditions' => $canViewHealth ? $sections['body_conditions'] : [],
                'diagnoses' => $canViewHealth ? $sections['diagnoses'] : [],
            ],
            lineage: [
                'birth_date' => $lineage?->getBirthDate(),
                'is_nursing' => $lineage?->isNursing(),
                'mother' => $sections['mother'],
                'father' => $sections['father'],
                'offspring' => $sections['offspring'],
            ],
            traceability: [
                'movements' => $sections['movements'],
                'category_changes' => $sections['category_changes'],
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAnimalSection(CaravanEntity $caravan): array
    {
        $death = $caravan->getDeath();
        $exit = $caravan->getExit();
        $castrationStatus = $caravan->getCastrationStatus();
        $castrationRecord = $caravan->getCastration();
        $dehorningStatus = $caravan->getDehorningStatus();
        $dehorningRecord = $caravan->getDehorning();

        return [
            'id' => $caravan->getId(),
            'identification' => $caravan->findIdentification()?->getValue(),
            'label' => $caravan->label(),
            'is_tagged' => $caravan->isTagged(),
            'tagged_at' => $caravan->getTaggedAt(),
            'sex' => $caravan->getSex()->value,
            'teeth' => $caravan->getTeeth(),
            'breed' => $caravan->getBreedName(),
            'color' => $caravan->getColorName(),
            'category_name' => $caravan->getCategoryName() ?? $caravan->getCategoryCode(),
            'subcategory_name' => $caravan->getSubcategoryName(),
            'batch_name' => $caravan->getBatchName(),
            'farm_name' => $caravan->getFarmName(),
            'provenance' => $caravan->getProvenance()?->toArray(),
            'provider_name' => $caravan->getProviderName(),
            'renspa' => $caravan->getRenspa(),
            'entry_date' => $caravan->getEntryDate()?->format('Y-m-d'),
            'entry_weight' => $caravan->getEntryWeight(),
            'current_weight' => $caravan->getCurrentWeight() ?? $caravan->getEntryWeight(),
            'exit_weight' => $caravan->getExitWeight(),
            'is_operational' => $caravan->getBatchId() !== null && $caravan->getProviderId() === null,
            'is_dead' => $caravan->isDead(),
            'death' => $death !== null ? [
                'date' => $death->date,
                'cause' => $death->causeName,
                'observations' => $death->observations,
            ] : null,
            'exit' => $exit !== null ? [
                'date' => $exit->date,
                'order_code' => $exit->orderCode,
                'order_id' => $exit->orderId,
            ] : null,
            'castration' => ($castrationStatus !== null || $castrationRecord !== null) ? [
                'status' => $castrationStatus?->value,
                'status_label' => $castrationStatus?->label(),
                'date' => $castrationRecord?->castratedOn,
                'method' => $castrationRecord?->method?->label() ?? $castrationRecord?->method?->value,
            ] : null,
            'dehorning' => ($dehorningStatus !== null || $dehorningRecord !== null) ? [
                'status' => $dehorningStatus?->value,
                'status_label' => $dehorningStatus?->label(),
                'date' => $dehorningRecord?->dehornedOn,
                'method' => $dehorningRecord?->method?->value,
                'method_label' => $dehorningRecord?->method?->label(),
                'category_name' => $dehorningRecord?->categoryName,
            ] : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return array<string, mixed>
     */
    private function buildWeightsSection(CaravanEntity $caravan, bool $allowed, array $records): array
    {
        if (! $allowed) {
            return [
                'allowed' => false,
                'summary' => null,
                'records' => [],
            ];
        }

        $entryWeight = $caravan->getEntryWeight();
        $currentWeight = $records !== []
            ? (float) $records[0]['weight']
            : ($caravan->getCurrentWeight() ?? $entryWeight);

        $chronological = array_reverse($records);
        $totalWeighings = count($chronological);
        $totalGainKg = null;
        $daysTracked = 0;

        if ($totalWeighings >= 2) {
            $first = $chronological[0];
            $last = $chronological[$totalWeighings - 1];
            $totalGainKg = round((float) $last['weight'] - (float) $first['weight'], 2);
            $daysTracked = (int) (new DateTimeImmutable((string) $first['date']))
                ->diff(new DateTimeImmutable((string) $last['date']))
                ->days;
        } elseif ($totalWeighings === 1 && $entryWeight !== null) {
            $totalGainKg = round((float) $chronological[0]['weight'] - $entryWeight, 2);
            if ($caravan->getEntryDate() !== null) {
                $daysTracked = (int) (new DateTimeImmutable($caravan->getEntryDate()->format('Y-m-d')))
                    ->diff(new DateTimeImmutable((string) $chronological[0]['date']))
                    ->days;
            }
        }

        $adpvRecords = array_values(array_filter(
            $chronological,
            static fn (array $r): bool => (bool) ($r['affects_adpv'] ?? false)
        ));
        $adpvKgDay = null;
        if (count($adpvRecords) >= 2) {
            $firstAdpv = $adpvRecords[0];
            $lastAdpv = $adpvRecords[count($adpvRecords) - 1];
            $adpvDays = (int) (new DateTimeImmutable((string) $firstAdpv['date']))
                ->diff(new DateTimeImmutable((string) $lastAdpv['date']))
                ->days;
            if ($adpvDays > 0) {
                $adpvKgDay = round(((float) $lastAdpv['weight'] - (float) $firstAdpv['weight']) / $adpvDays, 3);
            }
        }

        return [
            'allowed' => true,
            'summary' => [
                'entry_weight' => $entryWeight,
                'current_weight' => $currentWeight,
                'total_gain_kg' => $totalGainKg,
                'adpv_kg_day' => $adpvKgDay,
                'days_tracked' => $daysTracked,
                'total_weighings' => $totalWeighings,
            ],
            'records' => $records,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $gestationsHistory
     * @param  list<array<string, mixed>>  $bullEvaluations
     * @return array<string, mixed>
     */
    private function buildReproductionSection(
        CaravanEntity $caravan,
        bool $allowed,
        array $gestationsHistory,
        array $bullEvaluations,
        array $reproductiveHistory = []
    ): array {
        if (! $allowed) {
            return [
                'allowed' => false,
                'is_breeding_eligible' => null,
                'exclusion_reason' => null,
                'reproductive_status' => null,
                'physiological_state' => null,
                'stillborn_count' => 0,
                'last_stillborn_date' => null,
                'active_gestation' => null,
                'gestations_history' => [],
                'reproductive_history' => [],
                'bull_evaluations' => [],
            ];
        }

        $eligibility = $caravan->getBreedingEligibility();
        $isEligible = $eligibility?->isEligible ?? true;
        $activeGestation = $caravan->getActiveGestation();
        $stillbirths = $caravan->getStillbirths();

        return [
            'allowed' => true,
            'is_breeding_eligible' => $isEligible,
            'exclusion_reason' => $eligibility?->reason?->label(),
            'reproductive_status' => ReproductiveStatus::of($caravan->isReproductiveCategory(), $isEligible)->value,
            'physiological_state' => $caravan->getSex() === AnimalSex::FEMALE ? [
                'code' => $caravan->getPhysiologicalState()->value,
                'label' => $caravan->getPhysiologicalState()->label(),
                'is_pregnant' => $caravan->isPregnant(),
                'is_nursing' => $caravan->hasCalfAtFoot(),
                'nursing_calves_count' => $caravan->getNursingCalvesCount() ?? 0,
                'gestation_stage' => $caravan->getGestationStage()?->value,
                'gestation_months' => $caravan->getGestationMonths(),
                // She lost her calf: the day her milk is taken to last (possible nurse cow).
                'milk_until' => $caravan->calfLossMilkUntil(),
                'calf_lost_on' => $caravan->latestCalfLoss()?->getEndDate(),
            ] : null,
            'stillborn_count' => count($stillbirths),
            'last_stillborn_date' => ($stillbirths[0] ?? null)?->getEndDate(),
            'active_gestation' => $activeGestation !== null ? [
                'service_start_date' => $activeGestation->getStartDate(),
                'estimated_calving_date' => $activeGestation->getEstimatedDueDate(),
                'gestation_months' => $activeGestation->getGestationMonths(),
                'calving_overdue' => $activeGestation->isCalvingOverdue(),
                'sires' => array_map(static fn ($sire): array => [
                    'type' => $sire->isSemenSire() ? 'semen_sire' : 'caravan',
                    'id' => $sire->getSireId(),
                    'semen_sire_id' => $sire->getSemenSireId(),
                    'identification' => $sire->getSireIdentification(),
                    'is_confirmed' => $sire->isConfirmed(),
                ], $activeGestation->getSires()),
            ] : null,
            'gestations_history' => $gestationsHistory,
            // Services with their verdict and pregnancies with how they ended, newest first.
            'reproductive_history' => $reproductiveHistory,
            'bull_evaluations' => $bullEvaluations,
        ];
    }
}
