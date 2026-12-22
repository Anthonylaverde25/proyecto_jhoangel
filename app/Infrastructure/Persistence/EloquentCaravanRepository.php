<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Entities\CaravanEntity;
use App\Core\ValueObjects\AnimalLabel;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\ValueObjects\CaravanNumber;
use App\Core\Enums\GestationStatus;
use App\Core\ValueObjects\CaravanSummaryCriteria;
use App\Infrastructure\Persistence\Support\LastEmptyTacto;
use App\Core\Enums\PhysiologicalState;
use App\Core\ValueObjects\CaravanSummaryRow;
use App\Core\ValueObjects\PaginatedResult;
use App\Models\Caravan;
use Illuminate\Support\Facades\DB;
use App\Application\Mappers\CaravanMapper;
use App\Core\Enums\AnimalSex;
use App\Core\Enums\BreedingExclusionReason;
use App\Core\Enums\CastrationMethod;
use App\Core\Enums\DehorningMethod;
use App\Infrastructure\Persistence\Queries\PrimiparitySubquery;
use App\Core\Services\CastrationPolicy;
use App\Core\Services\DehorningPolicy;
use App\Core\ValueObjects\BreedingEligibility;

class EloquentCaravanRepository implements ICaravanRepository
{
    public function save(CaravanEntity $caravan): CaravanEntity
    {
        $model = $caravan->getId() !== null ? Caravan::find($caravan->getId()) : null;
        $model = CaravanMapper::toModel($caravan, $model);
        $model->save();

        if ($caravan->getReproductiveDetails() !== null) {
            $details = $caravan->getReproductiveDetails();
            $model->femaleDetail()->updateOrCreate(
                ['caravan_id' => $model->id],
                [
                    'is_empty' => $details->isEmpty(),
                    'arrival_category' => $details->getArrivalCategory(),
                ]
            );
        } else {
            $model->femaleDetail()->delete();
        }

        // Persistir Gestaciones
        foreach ($caravan->getGestations() as $gestation) {
            $gestationModel = $model->gestations()->updateOrCreate(
                ['id' => $gestation->getId()],
                [
                    'start_date' => $gestation->getStartDate(),
                    'estimated_due_date' => $gestation->getEstimatedDueDate(),
                    'is_current' => $gestation->isCurrent(),
                    'gestation_stage' => $gestation->getGestationStage()?->value,
                    'gestation_months' => $gestation->getGestationMonths(),
                    'success' => $gestation->getSuccess(),
                    'loss_reason_id' => $gestation->getLossReasonId(),
                    'loss_notes' => $gestation->getLossNotes(),
                    'loss_gestation_months' => $gestation->getLossGestationMonths(),
                    'calf_died_at_foot' => $gestation->isCalfDiedAtFoot(),
                    'end_date' => $gestation->getEndDate(),
                    'notes' => $gestation->getNotes(),
                    'service_order_id' => $gestation->getServiceOrderId(),
                    'calving_overdue_reported_at' => $gestation->getCalvingOverdueReportedAt(),
                ]
            );

            // Sincronizar sires (caravan bulls + external semen sires)
            $this->syncGestationSires((int) $gestationModel->id, $gestation->getSires());
        }

        return CaravanMapper::toEntity($model->load(['categoryRelation', 'subcategoryRelation', 'breedRelation', 'colorRelation', 'currentWeight', 'femaleDetail', 'gestations.sires', 'gestations.semenSires', 'gestations.lossReason', 'lineage.mother', 'lineage.father', 'lineage.semenSire', 'death.cause', 'exitLine.exitOrder', 'activeCastration.fromCategory', 'activeDehorning.category']));
    }

    public function findByIdentification(CaravanNumber $identification): ?CaravanEntity
    {
        $model = Caravan::with(['categoryRelation', 'subcategoryRelation', 'breedRelation', 'colorRelation', 'currentWeight', 'femaleDetail', 'gestations.sires', 'gestations.semenSires', 'gestations.lossReason', 'lineage.mother', 'lineage.father', 'lineage.semenSire', 'death.cause', 'exitLine.exitOrder', 'activeCastration.fromCategory', 'activeDehorning.category'])
            ->where('identification', $identification->getValue())
            ->first();
        
        return $model ? CaravanMapper::toEntity($model) : null;
    }

    public function findByIdentifications(array $identifications): array
    {
        $values = array_values(array_unique(array_filter(
            array_map(static fn ($raw) => trim((string) $raw), $identifications),
            static fn (string $value): bool => $value !== ''
        )));

        if ($values === []) {
            return [];
        }

        $models = Caravan::with(['categoryRelation', 'subcategoryRelation', 'breedRelation', 'colorRelation', 'currentWeight', 'femaleDetail', 'gestations.sires', 'gestations.semenSires', 'gestations.lossReason', 'lineage.mother', 'lineage.father', 'lineage.semenSire', 'death.cause', 'exitLine.exitOrder', 'activeCastration.fromCategory', 'activeDehorning.category'])
            ->whereIn('identification', $values)
            ->withCount(['offspringAsMother as nursing_calves_count' => fn ($q) => $q->where('is_nursing', true)])
            ->withMax('serviceExposures as last_exposed_from', 'exposed_from')
            ->withMax('serviceExposures as last_diagnosed_at', 'diagnosed_at')
            ->get();

        $resolved = [];

        foreach ($models as $model) {
            $resolved[mb_strtoupper(trim((string) $model->identification))] = CaravanMapper::toEntity($model);
        }

        return $resolved;
    }

    public function findOwnershipByIdentifications(array $identifications): array
    {
        $values = array_values(array_unique(array_filter(
            array_map(static fn ($raw) => trim((string) $raw), $identifications),
            static fn (string $value): bool => $value !== ''
        )));

        if ($values === []) {
            return [];
        }

        $rows = Caravan::withoutGlobalScopes()
            ->leftJoin('batches', 'batches.id', '=', 'caravans.batch_id')
            ->whereIn('caravans.identification', $values)
            ->get([
                'caravans.id',
                'caravans.identification',
                'caravans.company_id',
                'caravans.batch_id',
                'batches.name as batch_name',
            ]);

        $resolved = [];

        foreach ($rows as $row) {
            $identification = (string) $row->identification;
            $resolved[$identification] = new \App\Core\ValueObjects\CaravanOwnership(
                (int) $row->id,
                $identification,
                (int) $row->company_id,
                $row->batch_id !== null ? (int) $row->batch_id : null,
                $row->batch_name !== null ? (string) $row->batch_name : null,
            );
        }

        return $resolved;
    }

    public function findByIdentificationGlobal(CaravanNumber $identification): ?CaravanEntity
    {
        $model = Caravan::withoutGlobalScopes()
            ->with(['categoryRelation', 'subcategoryRelation', 'breedRelation', 'colorRelation', 'currentWeight', 'femaleDetail', 'gestations.sires', 'gestations.semenSires', 'gestations.lossReason', 'lineage.mother', 'lineage.father', 'lineage.semenSire', 'death.cause', 'exitLine.exitOrder', 'activeCastration.fromCategory', 'activeDehorning.category'])
            ->where('identification', $identification->getValue())
            ->first();
        
        return $model ? CaravanMapper::toEntity($model) : null;
    }

    public function findIdsInExternalBatches(array $caravanIds): array
    {
        if (empty($caravanIds)) {
            return [];
        }

        return Caravan::whereIn('id', $caravanIds)
            ->whereHas('batch', fn ($batchQb) => $batchQb->whereNotNull('farm_id'))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function findById(int $id): ?CaravanEntity
    {
        $model = Caravan::with(['categoryRelation', 'subcategoryRelation', 'breedRelation', 'colorRelation', 'batch.farm.provider', 'provider', 'currentWeight', 'femaleDetail', 'gestations.sires', 'gestations.semenSires', 'gestations.lossReason', 'lineage.mother', 'lineage.father', 'lineage.semenSire', 'death.cause', 'exitLine.exitOrder', 'activeCastration.fromCategory', 'activeDehorning.category'])
            ->withExists('openServiceExposures as is_in_service')
            ->withCount(['offspringAsMother as nursing_calves_count' => fn ($q) => $q->where('is_nursing', true)])
            ->withMax('serviceExposures as last_exposed_from', 'exposed_from')
            ->withMax('serviceExposures as last_diagnosed_at', 'diagnosed_at')
            ->find($id);
        
        return $model ? CaravanMapper::toEntity($model) : null;
    }

    public function countOwn(): int
    {
        $query = Caravan::query();
        $this->applyOwnScope($query);

        return $query->count();
    }

    public function getDemographicsBreakdown(): array
    {
        $baseQuery = Caravan::query();
        $this->applyOwnScope($baseQuery);

        $sexRows = (clone $baseQuery)
            ->select('sex', \Illuminate\Support\Facades\DB::raw('count(*) as count'))
            ->groupBy('sex')
            ->get();

        $total = 0;
        $femalesCount = 0;
        $malesCount = 0;

        foreach ($sexRows as $row) {
            $count = (int) $row->count;
            $total += $count;
            $val = $row->sex instanceof \BackedEnum ? $row->sex->value : (is_scalar($row->sex) ? (string) $row->sex : null);
            if ($val === AnimalSex::FEMALE->value || $val === 'H') {
                $femalesCount += $count;
            } elseif ($val === AnimalSex::MALE->value || $val === 'M') {
                $malesCount += $count;
            }
        }

        $catRows = (clone $baseQuery)
            ->leftJoin('animal_categories', 'caravans.category_id', '=', 'animal_categories.id')
            ->select(
                'caravans.sex',
                'animal_categories.id as category_id',
                'animal_categories.name as category_name',
                'animal_categories.code as category_code',
                \Illuminate\Support\Facades\DB::raw('count(*) as count')
            )
            ->groupBy('caravans.sex', 'animal_categories.id', 'animal_categories.name', 'animal_categories.code')
            ->orderByDesc('count')
            ->get();

        $femaleCategories = [];
        $maleCategories = [];

        foreach ($catRows as $row) {
            $count = (int) $row->count;
            $val = $row->sex instanceof \BackedEnum ? $row->sex->value : (is_scalar($row->sex) ? (string) $row->sex : null);
            $isFemale = ($val === AnimalSex::FEMALE->value || $val === 'H');

            $catItem = [
                'id' => $row->category_id ? (int) $row->category_id : 0,
                'name' => $row->category_name ?? ($isFemale ? 'Hembra sin categoría' : 'Macho sin categoría'),
                'code' => $row->category_code ?? 'S/C',
                'count' => $count,
                'percentage' => $isFemale
                    ? ($femalesCount > 0 ? round(($count / $femalesCount) * 100, 1) : 0.0)
                    : ($malesCount > 0 ? round(($count / $malesCount) * 100, 1) : 0.0),
            ];

            if ($isFemale) {
                $femaleCategories[] = $catItem;
            } else {
                $maleCategories[] = $catItem;
            }
        }

        return [
            'total' => $total,
            'by_sex' => [
                'females' => [
                    'count' => $femalesCount,
                    'percentage' => $total > 0 ? round(($femalesCount / $total) * 100, 1) : 0.0,
                    'categories' => $femaleCategories,
                ],
                'males' => [
                    'count' => $malesCount,
                    'percentage' => $total > 0 ? round(($malesCount / $total) * 100, 1) : 0.0,
                    'categories' => $maleCategories,
                ],
            ],
        ];
    }

    /**
     * Own animals: no batch, or an own batch (one without a farm: every farm is a provider's, D21).
     */
    private function applyOwnScope(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $query->where(function ($q) {
            $q->whereNull('batch_id')
              ->orWhereHas('batch', fn ($qb) => $qb->whereNull('farm_id'));
        });
    }

    public function paginateSummary(CaravanSummaryCriteria $criteria): PaginatedResult
    {
        $query = Caravan::query()
            ->with([
                'categoryRelation:id,name,code,is_reproductive',
                'subcategoryRelation:id,name',
                'breedRelation:id,name',
                'batch:id,name,farm_id',
                'batch.farm:id,name',
                'currentWeight:id,caravan_id,weight,current',
                // An untagged calf is shown by its mother's tag.
                'lineage:id,caravan_id,mother_id',
                'lineage.mother:id,identification',
                'death:id,caravan_id,death_date,death_cause_id',
                'death.cause:id,name',
                // The "Vendida" mark of an animal that left by an exit order.
                'exitLine:id,caravan_id,exit_order_id,exited_at,status',
                'exitLine.exitOrder:id,code',
                'activeCastration.fromCategory',
                'activeDehorning.category',
            ])
            ->withExists(['gestations as has_current_gestation' => fn ($q) => $q->where('is_current', true)])
            ->addSelect(['service_order_code_on_stay' => DB::table('service_orders')
                ->join('service_order_males', 'service_order_males.service_order_id', '=', 'service_orders.id')
                ->whereColumn('service_order_males.male_caravan_id', 'caravans.id')
                ->where('service_order_males.status', \App\Core\Enums\ServiceOrderMaleStatus::ACTIVE->value)
                ->where('service_orders.status', \App\Core\Enums\ServiceOrderStatus::APPROVED->value)
                ->select('service_orders.code')
                ->limit(1)])
            ->addSelect(['is_primiparous' => PrimiparitySubquery::make()]);

        if ($criteria->scope === 'own') {
            $this->applyOwnScope($query);
        } elseif ($criteria->scope === 'external') {
            $query->where(function ($q) {
                $q->whereNotNull('provider_id')
                  ->orWhereHas('batch', fn ($batchQb) => $batchQb->whereNotNull('farm_id'));
            });
        }

        if ($criteria->isUnassigned()) {
            $query->where(fn ($q) => $q->whereNull('batch_id')->orWhere('batch_id', 0));
        } elseif ($criteria->specificBatchId() !== null) {
            $query->where('batch_id', $criteria->specificBatchId());
        }

        if ($criteria->sex !== null) {
            $query->where('sex', $criteria->sex);
        }

        if ($criteria->categoryId !== null) {
            $query->where('category_id', $criteria->categoryId);
        }

        if ($criteria->gestation !== null) {
            $query->gestationStatus($criteria->gestation);
        }

        $term = trim((string) $criteria->search);
        if ($term !== '') {
            // "DSTT06" or "dst t 06" also finds "DST-T-06": tags compared without separators.
            $compact = (string) preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($term));
            $query->where(function ($q) use ($term, $compact) {
                $q->where('identification', 'LIKE', "%{$term}%")
                  ->when($compact !== '', fn ($cq) => $cq->orWhereRaw(
                      "REPLACE(REPLACE(REPLACE(REPLACE(UPPER(identification), '-', ''), '_', ''), ' ', ''), '.', '') LIKE ?",
                      ["%{$compact}%"]
                  ))
                  // "4521" also finds "Cría de 4521": an untagged calf by its mother's tag.
                  ->orWhere(fn ($uq) => $uq->whereNull('identification')
                      ->whereHas('lineage.mother', fn ($mq) => $mq->where('identification', 'LIKE', "%{$term}%")))
                  ->orWhereHas('breedRelation', fn ($bq) => $bq->where('name', 'LIKE', "%{$term}%"))
                  ->orWhereHas('categoryRelation', fn ($cq) => $cq->where('name', 'LIKE', "%{$term}%"));
            });
        }

        if ($criteria->sort === CaravanSummaryCriteria::SORT_RECENT) {
            $query->orderByDesc('batch_assigned_at')->orderByDesc('id');
        } else {
            if ($term !== '') {
                $upperTerm = mb_strtoupper($term);
                $query->orderByRaw('CASE WHEN UPPER(TRIM(identification)) = ? THEN 0 ELSE 1 END', [$upperTerm]);
                if ($compact !== '') {
                    $query->orderByRaw(
                        "CASE WHEN REPLACE(REPLACE(REPLACE(REPLACE(UPPER(identification), '-', ''), '_', ''), ' ', ''), '.', '') = ? THEN 0 ELSE 1 END",
                        [$compact]
                    );
                }
            }
            // Untagged calves go last (portable across MySQL and SQLite).
            $query->orderByRaw('identification IS NULL')->orderBy('identification');
        }

        $paginator = $query->paginate($criteria->perPage, ['*'], 'page', $criteria->page);

        // Females without a pregnancy: the ones that may have lost their calf.
        $notPregnant = array_values(array_map(
            static fn (Caravan $model): int => (int) $model->id,
            array_filter($paginator->items(), static fn (Caravan $model): bool => !$model->has_current_gestation
                && ($model->sex instanceof \BackedEnum ? $model->sex->value : $model->sex) === AnimalSex::FEMALE->value),
        ));
        $losses = $this->calfLossStates($notPregnant);
        $empties = LastEmptyTacto::of($notPregnant);

        return new PaginatedResult(
            items: array_map(fn (Caravan $model) => $this->toSummaryRow($model, $losses[(int) $model->id] ?? null, $empties[(int) $model->id] ?? null), $paginator->items()),
            total: $paginator->total(),
            page: $paginator->currentPage(),
            perPage: $paginator->perPage(),
        );
    }

    /**
     * The calf-loss state of the listed females without a pregnancy, derived by the full entity
     * (same rule as the datasheet): only those whose last closed gestation was lost are loaded.
     *
     * @param list<int> $femaleIds
     * @return array<int, array{code: string, label: string, milk_until: ?string}>
     */
    private function calfLossStates(array $femaleIds): array
    {
        if ($femaleIds === []) {
            return [];
        }

        $candidates = DB::table('caravan_gestations')
            ->whereIn('caravan_id', $femaleIds)
            ->where('is_current', false)
            ->where(fn ($q) => $q->where('calf_died_at_foot', true)->orWhereNotNull('loss_reason_id'))
            ->distinct()
            ->pluck('caravan_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if ($candidates === []) {
            return [];
        }

        $states = [];
        $models = Caravan::with(['categoryRelation', 'gestations.lossReason'])
            ->withExists('openServiceExposures as is_in_service')
            ->withCount(['offspringAsMother as nursing_calves_count' => fn ($q) => $q->where('is_nursing', true)])
            ->withMax('serviceExposures as last_exposed_from', 'exposed_from')
            ->withMax('serviceExposures as last_diagnosed_at', 'diagnosed_at')
            ->whereIn('id', $candidates)
            ->get();
        foreach ($models as $model) {
            $entity = CaravanMapper::toEntity($model);
            $state = $entity->getPhysiologicalState();
            if (in_array($state, [PhysiologicalState::CALF_LOST_LACTATING, PhysiologicalState::CALF_LOST], true)) {
                $states[(int) $model->id] = [
                    'code' => $state->value,
                    'label' => $state->label(),
                    'milk_until' => $entity->calfLossMilkUntil(),
                ];
            }
        }

        return $states;
    }

    /**
     * @param array{code: string, label: string, milk_until: ?string}|null $calfLoss
     * @param array{date: string, order_id: int, order_code: string}|null $emptyTacto
     */
    private function toSummaryRow(Caravan $model, ?array $calfLoss = null, ?array $emptyTacto = null): CaravanSummaryRow
    {
        $currentWeight = $model->currentWeight?->weight ?? $model->entry_weight;
        $sex = $model->sex instanceof \BackedEnum ? (string) $model->sex->value : (string) $model->sex;
        $entryDate = $model->entry_date ?? $model->created_at;
        $isReproductiveCategory = $model->categoryRelation !== null ? (bool) $model->categoryRelation->is_reproductive : null;
        $breeds = $isReproductiveCategory !== false;
        $status = match (true) {
            (bool) $model->has_current_gestation => GestationStatus::PREGNANT,
            $emptyTacto !== null => GestationStatus::EMPTY,
            default => GestationStatus::UNDIAGNOSED,
        };

        $activeCastration = $model->relationLoaded('activeCastration') ? $model->activeCastration : null;
        $catCode = $model->categoryRelation?->code;
        $animalSexEnum = AnimalSex::tryFrom($sex) ?? AnimalSex::FEMALE;
        $castrationPolicy = new CastrationPolicy();
        $castrationStatus = $castrationPolicy->status($animalSexEnum, $catCode, $activeCastration !== null);
        $castrationData = $activeCastration !== null ? [
            'id'           => (int) $activeCastration->id,
            'castrated_on' => $activeCastration->castrated_on instanceof \DateTimeInterface ? $activeCastration->castrated_on->format('Y-m-d') : substr((string) $activeCastration->castrated_on, 0, 10),
            'method'       => $activeCastration->method,
            'method_label' => $activeCastration->method ? CastrationMethod::tryFrom($activeCastration->method)?->label() : null,
            'notes'        => $activeCastration->notes,
        ] : null;

        $activeDehorning = $model->relationLoaded('activeDehorning') ? $model->activeDehorning : null;
        $dehorningPolicy = new DehorningPolicy();
        $dehorningStatus = $dehorningPolicy->status($animalSexEnum, $activeDehorning !== null);
        $dehorningData = $activeDehorning !== null ? [
            'id'            => (int) $activeDehorning->id,
            'dehorned_on'   => $activeDehorning->dehorned_on instanceof \DateTimeInterface ? $activeDehorning->dehorned_on->format('Y-m-d') : substr((string) $activeDehorning->dehorned_on, 0, 10),
            'method'        => $activeDehorning->method,
            'method_label'  => $activeDehorning->method ? DehorningMethod::tryFrom($activeDehorning->method)?->label() : null,
            'notes'         => $activeDehorning->notes,
            'category_id'   => $activeDehorning->category_id ? (int) $activeDehorning->category_id : null,
            'category_code' => $activeDehorning->category?->code,
            'category_name' => $activeDehorning->category?->name,
        ] : null;

        return new CaravanSummaryRow(
            id: (int) $model->id,
            identification: $model->identification !== null ? (string) $model->identification : null,
            categoryId: $model->category_id,
            categoryName: $model->categoryRelation?->name,
            subcategoryId: $model->subcategory_id,
            subcategoryName: $model->subcategoryRelation?->name,
            teeth: $model->teeth,
            entryWeight: $model->entry_weight !== null ? (float) $model->entry_weight : null,
            currentWeight: $currentWeight !== null ? (float) $currentWeight : null,
            breedId: $model->breed_id,
            breedName: $model->breedRelation?->name,
            sex: $sex,
            entryDate: $entryDate?->format('m/Y'),
            batchId: $model->batch_id,
            batchName: $model->batch?->name,
            farmName: $model->batch?->farm?->name,
            batchAssignedAt: $model->batch_assigned_at !== null ? \DateTimeImmutable::createFromInterface($model->batch_assigned_at) : null,
            gestationStatus: $sex === AnimalSex::FEMALE->value && $breeds ? $status->value : null,
            isBreedingEligible: (bool) ($model->is_breeding_eligible ?? true),
            breedingExclusionReason: $model->breeding_exclusion_reason,
            isReproductiveCategory: $isReproductiveCategory,
            label: AnimalLabel::of($model->identification, $model->lineage?->mother?->identification, $sex),
            deathDate: $model->death?->death_date?->format('Y-m-d'),
            deathCause: $model->death?->cause?->name,
            exitDate: $model->exitLine?->exited_at?->format('Y-m-d'),
            exitOrderCode: $model->exitLine?->exitOrder?->code,
            castrationStatus: $castrationStatus?->value,
            castrationStatusLabel: $castrationStatus?->label(),
            castration: $castrationData,
            serviceOrderCodeOnStay: $model->service_order_code_on_stay !== null ? (string) $model->service_order_code_on_stay : null,
            dehorningStatus: $dehorningStatus?->value,
            dehorningStatusLabel: $dehorningStatus?->label(),
            dehorning: $dehorningData,
            isPrimiparous: $model->categoryRelation?->code === 'VACA' && (bool) $model->is_primiparous,
            calfLoss: $calfLoss,
            emptyTacto: $breeds && $status === GestationStatus::EMPTY ? $emptyTacto : null,
        );
    }

    public function findAll(?string $scope = 'own'): array
    {
        $query = Caravan::with([
            'categoryRelation',
            'subcategoryRelation',
            'breedRelation',
            'colorRelation',
            'batch.farm.provider',
            'currentWeight',
            'femaleDetail',
            'gestations.sires', 'gestations.semenSires', 'gestations.lossReason',
            'lineage.mother',
            'lineage.father',
            'lineage.semenSire',
            'death.cause',
            'provider',
            'activeCastration.fromCategory',
            'activeDehorning.category',
        ])->withExists('openServiceExposures as is_in_service')
            ->withCount(['offspringAsMother as nursing_calves_count' => fn ($q) => $q->where('is_nursing', true)])
            ->withMax('serviceExposures as last_exposed_from', 'exposed_from')
            ->withMax('serviceExposures as last_diagnosed_at', 'diagnosed_at');

        if ($scope === 'own') {
            $this->applyOwnScope($query);
        } elseif ($scope === 'external') {
            $query->where(function ($q) {
                $q->whereNotNull('provider_id')
                  ->orWhereHas('batch', fn ($batchQb) => $batchQb->whereNotNull('farm_id'));
            });
        }

        return $query->get()->map(fn($model) => CaravanMapper::toEntity($model))->toArray();
    }


    public function delete(int $id): bool
    {
        return (bool) Caravan::destroy($id);
    }

    public function findResidentAnimalsByBatch(int $batchId): array
    {
        return Caravan::inPossession()->resident()->where('caravans.batch_id', $batchId)
            ->orderBy('caravans.id')
            ->get(['caravans.id', 'caravans.category_id', 'caravans.sex'])
            ->mapWithKeys(static fn ($row): array => [(int) $row->id => [
                'categoryId' => $row->category_id !== null ? (int) $row->category_id : null,
                'sex' => $row->sex instanceof \BackedEnum ? (string) $row->sex->value : (string) $row->sex,
            ]])
            ->all();
    }

    public function countByBatch(int $batchId): int
    {
        return Caravan::inPossession()->where('caravans.batch_id', $batchId)->count();
    }

    public function countResidentByBatch(int $batchId): int
    {
        return Caravan::inPossession()->resident()->where('caravans.batch_id', $batchId)->count();
    }

    public function untaggedLabels(array $caravanIds): array
    {
        if ($caravanIds === []) {
            return [];
        }

        $labels = [];

        Caravan::query()
            ->with('lineage.mother:id,identification')
            ->whereIn('id', array_values(array_unique($caravanIds)))
            ->whereNull('identification')
            ->get(['id', 'sex'])
            ->each(function (Caravan $calf) use (&$labels): void {
                $labels[(int) $calf->id] = AnimalLabel::of(null, $calf->lineage?->mother?->identification, $calf->sex);
            });

        return $labels;
    }

    public function findUntaggedCalvesByBatch(int $batchId): array
    {
        return DB::table('caravans')
            ->join('caravan_lineage', 'caravan_lineage.caravan_id', '=', 'caravans.id')
            ->join('caravans as mothers', 'mothers.id', '=', 'caravan_lineage.mother_id')
            ->where('caravans.batch_id', $batchId)
            ->whereNull('caravans.identification')
            // A calf that died before being tagged is never tagged.
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('caravan_deaths')->whereColumn('caravan_deaths.caravan_id', 'caravans.id'))
            ->orderBy('caravan_lineage.birth_date')
            ->orderBy('mothers.identification')
            ->get([
                'caravans.id',
                'caravans.sex',
                'caravans.entry_weight',
                'caravan_lineage.birth_date',
                'caravan_lineage.mother_id',
                'mothers.identification as mother_identification',
            ])
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'label' => AnimalLabel::of(null, (string) $row->mother_identification, (string) $row->sex),
                'sex' => $row->sex instanceof \BackedEnum ? (string) $row->sex->value : (string) $row->sex,
                'birth_date' => substr((string) $row->birth_date, 0, 10),
                'birth_weight' => $row->entry_weight !== null ? (float) $row->entry_weight : null,
                'mother_id' => (int) $row->mother_id,
                'mother_identification' => (string) $row->mother_identification,
            ])
            ->values()
            ->all();
    }

    public function countWeighedByBatch(int $batchId): int
    {
        return Caravan::inPossession()->resident()->where('caravans.batch_id', $batchId)
            ->join('caravan_weights', 'caravans.id', '=', 'caravan_weights.caravan_id')
            ->where('caravan_weights.current', true)
            ->count();
    }

    public function getTotalWeightByBatch(int $batchId): ?float
    {
        $sum = Caravan::inPossession()->resident()->where('caravans.batch_id', $batchId)
            ->join('caravan_weights', 'caravans.id', '=', 'caravan_weights.caravan_id')
            ->where('caravan_weights.current', true)
            ->sum('caravan_weights.weight');

        // `sum` returns 0 for an empty set, which would state that the batch holds zero
        // kilos of cattle. That is true for an empty batch and meaningless otherwise, so
        // the caller decides by looking at the weighed count.
        return $sum !== null ? (float) $sum : null;
    }

    public function getLatestWeighingDateByBatch(int $batchId): ?\DateTimeInterface
    {
        $date = Caravan::inPossession()->resident()->where('caravans.batch_id', $batchId)
            ->join('caravan_weights', 'caravans.id', '=', 'caravan_weights.caravan_id')
            ->where('caravan_weights.current', true)
            ->max('caravan_weights.weighing_date');

        return $date !== null ? new \DateTimeImmutable((string) $date) : null;
    }

    public function moveCaravansToBatch(
        array $caravanIds,
        int $targetBatchId,
        ?int $categoryId = null,
        ?int $subcategoryId = null
    ): array {
        if ($caravanIds === []) {
            return [];
        }

        // The source batches have to be read BEFORE the move: afterwards the previous
        // membership is gone and there is no way to know which batches to recalculate.
        $sourceBatchIds = Caravan::whereIn('id', $caravanIds)
            ->whereNotNull('batch_id')
            ->distinct()
            ->pluck('batch_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $data = ['batch_id' => $targetBatchId];

        if ($categoryId !== null) {
            $data['category_id'] = $categoryId;
        }

        if ($subcategoryId !== null) {
            $data['subcategory_id'] = $subcategoryId;
        }

        // Query builder writes skip the model observer: stamp the arrival here, only on the
        // caravans that actually change batch.
        Caravan::whereIn('id', $caravanIds)
            ->where(fn ($q) => $q->whereNull('batch_id')->orWhere('batch_id', '!=', $targetBatchId))
            ->update(['batch_assigned_at' => now()]);

        Caravan::whereIn('id', $caravanIds)->update($data);

        return array_values(array_unique([...$sourceBatchIds, $targetBatchId]));
    }

    public function getAverageWeightByBatch(int $batchId): ?float
    {
        $avg = Caravan::where('batch_id', $batchId)
            ->join('caravan_weights', 'caravans.id', '=', 'caravan_weights.caravan_id')
            ->where('caravan_weights.current', true)
            ->avg('caravan_weights.weight');

        return $avg !== null ? (float) $avg : null;
    }

    public function getMinWeightByBatch(int $batchId): ?float
    {
        $min = Caravan::inPossession()->resident()->where('caravans.batch_id', $batchId)
            ->join('caravan_weights', 'caravans.id', '=', 'caravan_weights.caravan_id')
            ->where('caravan_weights.current', true)
            ->min('caravan_weights.weight');

        return $min !== null ? (float) $min : null;
    }

    public function getMaxWeightByBatch(int $batchId): ?float
    {
        $max = Caravan::inPossession()->resident()->where('caravans.batch_id', $batchId)
            ->join('caravan_weights', 'caravans.id', '=', 'caravan_weights.caravan_id')
            ->where('caravan_weights.current', true)
            ->max('caravan_weights.weight');

        return $max !== null ? (float) $max : null;
    }

    public function findBirthHistory(): array
    {
        $gestations = \App\Models\CaravanGestation::where('success', true)
            ->with(['caravan.batch', 'offspring.caravan.batch', 'offspring.caravan.death', 'offspring.caravan.activeCastration'])
            ->get();

        $nursingIds = $gestations
            ->flatMap(fn ($g) => $g->offspring)
            ->filter(fn ($lineage) => $lineage->caravan !== null && (bool) $lineage->is_nursing)
            ->map(fn ($lineage) => (int) $lineage->caravan_id)
            ->unique()
            ->values()
            ->all();
        $weights = $this->lastWeightsAfterBirth($nursingIds);

        $history = [];
        foreach ($gestations as $g) {
            foreach ($g->offspring as $lineage) {
                if ($lineage->caravan === null) {
                    continue;
                }

                $weight = $weights[(int) $lineage->caravan_id] ?? null;

                $history[] = new \App\Core\Entities\BirthHistoryEntity(
                    gestationId: (int) $g->id,
                    motherId: (int) $g->caravan_id,
                    motherIdentification: (string) ($g->caravan?->identification ?? ''),
                    birthDate: $g->end_date ? $g->end_date->format('Y-m-d') : '',
                    notes: $g->notes,
                    calfId: (int) $lineage->caravan_id,
                    calfIdentification: $lineage->caravan?->identification !== null ? (string) $lineage->caravan->identification : null,
                    isNursing: (bool) $lineage->is_nursing,
                    calfSex: $lineage->caravan?->sex?->value,
                    calfBatchName: $lineage->caravan?->batch?->name,
                    calfBatchId: $lineage->caravan?->batch_id !== null ? (int) $lineage->caravan->batch_id : null,
                    motherBatchId: $g->caravan?->batch_id !== null ? (int) $g->caravan->batch_id : null,
                    motherBatchName: $g->caravan?->batch?->name,
                    calfCategoryId: $lineage->caravan?->category_id !== null ? (int) $lineage->caravan->category_id : null,
                    calfSubcategoryId: $lineage->caravan?->subcategory_id !== null ? (int) $lineage->caravan->subcategory_id : null,
                    calfDeathDate: $lineage->caravan?->death?->death_date?->format('Y-m-d'),
                    calfWeight: $weight['weight'] ?? null,
                    calfWeighingDate: $weight['date'] ?? null,
                    calfIsCastrated: $lineage->caravan?->activeCastration !== null
                );
            }
        }

        return $history;
    }

    /**
     * The last weight of each calf taken after it was born. The birth weighing (its type, or its
     * source on older rows) is left out: averaged with later ones it would only reflect how many
     * calves were never weighed again.
     *
     * @param list<int> $caravanIds
     * @return array<int, array{weight: float, date: ?string}>
     */
    private function lastWeightsAfterBirth(array $caravanIds): array
    {
        if ($caravanIds === []) {
            return [];
        }

        $birthTypeId = \App\Models\WeighingType::idOf(\App\Core\Enums\WeighingTypeCode::BIRTH);

        $rows = \App\Models\CaravanWeight::whereIn('caravan_id', $caravanIds)
            ->where(fn ($query) => $query->whereNull('source')->orWhere('source', '!=', \App\Core\Enums\WeighingSource::BIRTH->value))
            ->when($birthTypeId > 0, fn ($query) => $query->where(
                fn ($type) => $type->whereNull('weighing_type_id')->orWhere('weighing_type_id', '!=', $birthTypeId)
            ))
            ->orderByDesc('weighing_date')
            ->orderByDesc('id')
            ->get(['caravan_id', 'weight', 'weighing_date']);

        $last = [];
        foreach ($rows as $row) {
            $id = (int) $row->caravan_id;

            if (!isset($last[$id])) {
                $date = $row->weighing_date;
                $last[$id] = [
                    'weight' => (float) $row->weight,
                    'date' => $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : ($date !== null ? substr((string) $date, 0, 10) : null),
                ];
            }
        }

        return $last;
    }

    public function updateBatchAndCategory(int $caravanId, int $batchId, ?int $categoryId = null, ?int $subcategoryId = null): void
    {
        $data = ['batch_id' => $batchId];
        if ($categoryId !== null) {
            $data['category_id'] = $categoryId;
        }
        if ($subcategoryId !== null) {
            $data['subcategory_id'] = $subcategoryId;
        }
        $this->stampBatchArrival($caravanId, $batchId);
        Caravan::where('id', $caravanId)->update($data);
    }

    public function updateBatchAndReclassify(int $caravanId, int $batchId, int $categoryId, ?int $subcategoryId = null): void
    {
        $this->stampBatchArrival($caravanId, $batchId);
        Caravan::where('id', $caravanId)->update([
            'batch_id' => $batchId,
            'category_id' => $categoryId,
            'subcategory_id' => $subcategoryId,
        ]);
    }

    /**
     * Query builder writes skip the model observer, so the arrival date is stamped here when the
     * caravan is about to change batch.
     */
    private function stampBatchArrival(int $caravanId, int $batchId): void
    {
        Caravan::where('id', $caravanId)
            ->where(fn ($q) => $q->whereNull('batch_id')->orWhere('batch_id', '!=', $batchId))
            ->update(['batch_assigned_at' => now()]);
    }

    public function updateCategory(int $caravanId, int $categoryId, ?int $subcategoryId): void
    {
        Caravan::where('id', $caravanId)->update([
            'category_id' => $categoryId,
            'subcategory_id' => $subcategoryId,
        ]);
    }

    public function updateTeeth(int $caravanId, int $teeth): void
    {
        Caravan::where('id', $caravanId)->update(['teeth' => $teeth]);
    }

    public function findGestatingByBatch(int $batchId): array
    {
        $models = Caravan::with(['breedRelation', 'batch', 'currentWeight', 'femaleDetail', 'gestations.sires', 'gestations.semenSires', 'gestations.lossReason', 'lineage.mother', 'lineage.father', 'lineage.semenSire', 'death.cause', 'exitLine.exitOrder'])
            ->where('batch_id', $batchId)
            ->whereHas('gestations', function ($query) {
                $query->where('is_current', true);
            })
            ->get();
            
        return $models->map(fn($model) => CaravanMapper::toEntity($model))->toArray();
    }

    public function findGestatingTagCandidates(int $companyId): array
    {
        return Caravan::inPossession()
            ->with(['batch:id,name', 'categoryRelation:id,code,name', 'gestations' => fn ($q) => $q->where('is_current', true)])
            ->where('caravans.company_id', $companyId)
            ->where('caravans.sex', AnimalSex::FEMALE->value)
            ->whereNotNull('caravans.identification')
            ->whereHas('gestations', fn ($q) => $q->where('is_current', true))
            ->get(['caravans.id', 'caravans.identification', 'caravans.batch_id', 'caravans.category_id'])
            ->map(static fn (Caravan $c): array => [
                'identification' => (string) $c->identification,
                'caravan_id' => (int) $c->id,
                'batch_name' => $c->batch?->name,
                'due_date' => $c->gestations->first()?->estimated_due_date?->format('Y-m-d'),
                'category_code' => $c->categoryRelation?->code,
                'category_name' => $c->categoryRelation?->name,
            ])
            ->values()
            ->all();
    }

    public function findServiceableFemaleIdsInBatch(int $batchId, bool $onlyBreedingEligible = false): array
    {
        return Caravan::inPossession()
            ->where('caravans.batch_id', $batchId)
            ->serviceableFemales()
            ->when($onlyBreedingEligible, fn ($q) => $q->where('caravans.is_breeding_eligible', true))
            ->pluck('caravans.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function findBreedingExcludedFemaleIdsInBatch(int $batchId): array
    {
        return Caravan::inPossession()
            ->where('caravans.batch_id', $batchId)
            ->where('caravans.sex', AnimalSex::FEMALE->value)
            ->where('caravans.is_breeding_eligible', false)
            ->whereDoesntHave('gestations', fn ($q) => $q->where('is_current', true))
            ->whereDoesntHave('categoryRelation', fn ($q) => $q->where('is_reproductive', false))
            ->pluck('caravans.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function findBreedingMales(int $companyId): array
    {
        return Caravan::inPossession()
            ->where('caravans.company_id', $companyId)
            ->where('caravans.sex', AnimalSex::MALE->value)
            ->whereDoesntHave('categoryRelation', fn ($q) => $q->where('is_reproductive', false))
            ->orderBy('caravans.identification')
            ->pluck('caravans.identification', 'caravans.id')
            ->mapWithKeys(fn ($tag, $id) => [(int) $id => (string) $tag])
            ->all();
    }

    public function findBreedingEligibility(int $caravanId): ?BreedingEligibility
    {
        $row = Caravan::withoutGlobalScopes()
            ->whereKey($caravanId)
            ->first(['is_breeding_eligible', 'breeding_exclusion_reason']);

        if ($row === null) {
            return null;
        }

        return new BreedingEligibility(
            (bool) $row->is_breeding_eligible,
            BreedingExclusionReason::tryFrom((string) $row->breeding_exclusion_reason)
        );
    }

    public function findCategoryBreedingProfile(int $caravanId): ?array
    {
        $category = Caravan::withoutGlobalScopes()
            ->whereKey($caravanId)
            ->with('categoryRelation:id,name,is_reproductive')
            ->first(['id', 'category_id'])
            ?->categoryRelation;

        return $category !== null ? ['name' => (string) $category->name, 'is_reproductive' => (bool) $category->is_reproductive] : null;
    }

    /**
     * @param \App\Core\ValueObjects\SireEntry[] $sires
     */
    private function syncGestationSires(int $gestationId, array $sires): void
    {
        $now = now();
        $desiredByKey = [];
        foreach ($sires as $sire) {
            $desiredByKey[$sire->key()] = $sire;
        }

        $existing = \Illuminate\Support\Facades\DB::table('gestation_sires')
            ->where('gestation_id', $gestationId)
            ->get(['id', 'sire_id', 'semen_sire_id', 'is_confirmed']);

        $existingByKey = [];
        $deleteIds = [];
        foreach ($existing as $row) {
            $key = $row->sire_id !== null ? "caravan:{$row->sire_id}" : "sire:{$row->semen_sire_id}";
            if (!isset($desiredByKey[$key])) {
                $deleteIds[] = (int) $row->id;
                continue;
            }
            $existingByKey[$key] = $row;
        }

        if ($deleteIds !== []) {
            \Illuminate\Support\Facades\DB::table('gestation_sires')->whereIn('id', $deleteIds)->delete();
        }

        foreach ($desiredByKey as $key => $sire) {
            $row = $existingByKey[$key] ?? null;
            if ($row !== null) {
                if ((bool) $row->is_confirmed !== $sire->isConfirmed()) {
                    \Illuminate\Support\Facades\DB::table('gestation_sires')
                        ->where('id', $row->id)
                        ->update(['is_confirmed' => $sire->isConfirmed(), 'updated_at' => $now]);
                }
                continue;
            }

            \Illuminate\Support\Facades\DB::table('gestation_sires')->insert([
                'gestation_id' => $gestationId,
                'sire_id' => $sire->getSireId(),
                'semen_sire_id' => $sire->getSemenSireId(),
                'is_confirmed' => $sire->isConfirmed(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function findResidentsInBatchTypes(int $companyId, array $batchTypeIds): array
    {
        if ($batchTypeIds === []) {
            return [];
        }

        return Caravan::with(['categoryRelation', 'subcategoryRelation', 'lineage.mother'])
            ->inPossession()
            ->resident()
            ->where('caravans.company_id', $companyId)
            ->whereHas('batch', fn ($batch) => $batch
                ->where('is_active', true)
                ->whereIn('batch_type_id', $batchTypeIds))
            ->orderBy('caravans.batch_id')
            ->orderBy('caravans.identification')
            ->get()
            ->map(fn (Caravan $model) => CaravanMapper::toEntity($model))
            ->all();
    }
}
