<?php

declare(strict_types=1);

namespace App\Application\UseCases\Caravans;

use App\Application\DTOs\RegisterCaravanDTO;
use App\Application\DTOs\UpsertCaravanResultDTO;
use App\Application\Services\BatchEntryGuard;
use App\Application\Services\CaravanBreedEditor;
use App\Application\Services\CaravanLoadPregnancyGuard;
use App\Application\Services\CaravanRecategorizer;
use App\Core\Entities\CaravanEntity;
use App\Core\Enums\AnimalCategory;
use App\Core\Exceptions\DomainException;
use App\Core\Interfaces\IAnimalCategoryRepository;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\ICompanyContext;
use App\Core\Services\CaravanTraceabilityService;
use App\Core\ValueObjects\CaravanNumber;
use App\Core\ValueObjects\FemaleReproductiveDetails;
use App\Core\Enums\AnimalSex;
use App\Core\Enums\GestationStage;
use App\Core\Enums\BatchWeightCause;

final class UpsertCaravanUseCase
{
    public function __construct(
        private readonly ICaravanRepository $caravanRepository,
        private readonly ICompanyContext $companyContext,
        private readonly CaravanTraceabilityService $traceabilityService,
        private readonly \App\Core\Services\BatchWeightService $batchWeightService,
        private readonly RecordCaravanWeightUseCase $recordCaravanWeightUseCase,
        private readonly IAnimalCategoryRepository $animalCategoryRepository,
        private readonly CaravanRecategorizer $recategorizer,
        private readonly CaravanLoadPregnancyGuard $pregnancyGuard,
        private readonly IBatchRepository $batchRepository,
        private readonly BatchEntryGuard $entryGuard,
        private readonly CaravanBreedEditor $breedEditor
    ) {
    }

    public function __invoke(RegisterCaravanDTO $dto): UpsertCaravanResultDTO
    {
        $identification = new CaravanNumber($dto->identification);
        $activeCompanyId = $this->companyContext->getCompanyId();
        
        // 1. Buscar en la compañía actual
        $existingEntity = $this->caravanRepository->findByIdentification($identification);
        $category = $dto->category !== null ? AnimalCategory::tryFrom($dto->category) : null;

        if ($existingEntity !== null) {
            return $this->handleUpdate($existingEntity, $dto, $category);
        }

        // 2. Si no existe localmente, buscar globalmente (Transferencia)
        $globalEntity = $this->caravanRepository->findByIdentificationGlobal($identification);
        if ($globalEntity !== null) {
            return $this->handleTransfer($globalEntity, $activeCompanyId, $dto, $category);
        }

        // 3. Si no existe en ningún lado, es una nueva llegada (Arrival)
        return $this->handleNewArrival($identification, $activeCompanyId, $dto, $category);
    }

    /**
     * Registers the animal as a new arrival of the active company, skipping the lookup that
     * would otherwise route an existing tag into an update or a transfer.
     *
     * The caller is responsible for having proved the tag is not registered anywhere; the
     * unique index on `identification` is the last line of defence if it was not.
     */
    public function registerNewArrival(RegisterCaravanDTO $dto): UpsertCaravanResultDTO
    {
        $category = $dto->category !== null ? AnimalCategory::tryFrom($dto->category) : null;

        return $this->handleNewArrival(
            new CaravanNumber($dto->identification),
            $this->companyContext->getCompanyId(),
            $dto,
            $category
        );
    }

    private function handleUpdate(CaravanEntity $entity, RegisterCaravanDTO $dto, ?AnimalCategory $category): UpsertCaravanResultDTO
    {
        $warnings = [];
        $oldBatchId = $entity->getBatchId();
        $oldWeight = $entity->getEntryWeight() ?? 0.0;
        
        $newBatchId = $dto->batchId;
        $newWeight = $dto->entryWeight !== null ? (float) $dto->entryWeight : null;

        // Determine if we should update entry_weight (only if it's currently null)
        $preservedEntryWeight = $entity->getEntryWeight() ?? $newWeight;

        $entity->updateDetails(
            (int) $dto->teeth,
            $preservedEntryWeight,
            null,
            $dto->sex,
            null,
            $newBatchId,
            $dto->breedId,
            $dto->colorId,
            $dto->categoryId,
            $dto->subcategoryId
        );

        [$catId, $subId] = $this->resolveCategoryIds($dto, $category);
        if ($catId !== null) {
            if ($this->recategorizer !== null && $entity->getId() !== null) {
                $refusals = $this->recategorizer->refusals([(int) $entity->getId() => (int) $catId]);
                if (isset($refusals[(int) $entity->getId()])) {
                    throw new DomainException($refusals[(int) $entity->getId()]);
                }
            }
            $entity->setCategoryId($catId);
        }
        if ($subId !== null) {
            $entity->setSubcategoryId($subId);
        }

        if ($entity->getSex() === AnimalSex::FEMALE) {
            $currentDetails = $entity->getReproductiveDetails();
            $isEmpty = $dto->isEmpty !== null ? $dto->isEmpty : ($currentDetails?->isEmpty() ?? true);
            $arrivalCategory = $currentDetails?->getArrivalCategory() ?? ($category ?? AnimalCategory::VACA);

            // A load never ends a pregnancy: a birth or a loss has its own flow.
            if ($entity->hasActiveGestation()) {
                if ($dto->isEmpty === true) {
                    $warnings[] = $this->pregnancyGuard->warningFor($entity);
                }
                $isEmpty = false;
            }

            $entity->recordFemaleDetails(new FemaleReproductiveDetails($isEmpty, $arrivalCategory));

            // Automatización Gestacional: Si está preñada y no tiene gestación activa, crear una
            if (!$isEmpty && !$entity->hasActiveGestation()) {
                $startDate = $dto->entryDate ?? date('Y-m-d');
                [$stage, $months] = $this->resolveGestationDetails($dto->gestationStage, $dto->gestationMonths);
                $entity->startNewGestation($startDate, $stage, $months);
            }
        }

        if ($newBatchId !== null && $newBatchId !== $oldBatchId) {
            $this->assertBatchTakes($entity, $newBatchId);
        }

        $breedBefore = $this->breedEditor->snapshot((int) $entity->getId());
        $this->caravanRepository->save($entity);
        // A breed changed by hand (3.4): chosen over the proposal, or a correction of the declared one.
        $this->breedEditor->afterBreedSaved((int) $entity->getId(), (int) $entity->getCompanyId(), $breedBefore);

        // Record weight in caravan_weights
        $weighingDateStr = $dto->entryDate ?? date('Y-m-d');
        $weighingDateObj = new \DateTime($weighingDateStr);
        $weightRecorded = false;
        if ($newWeight !== null) {
            ($this->recordCaravanWeightUseCase)(new \App\Application\DTOs\RecordCaravanWeightDTO(
                $entity->getId(),
                $newWeight,
                $weighingDateStr,
                'Weight updated via upsert'
            ));
            $weightRecorded = true;
        }

        // Recalculate Batch weights. The animal changed batch, so for both series this
        // is a change of composition and not a weighing.
        if ($oldBatchId !== null && $oldBatchId !== $newBatchId) {
            $this->batchWeightService->recalculateBatchWeight($oldBatchId, BatchWeightCause::MOVEMENT_OUT, $weighingDateObj);
        }

        if ($newBatchId !== null && !$weightRecorded && $newBatchId !== $oldBatchId) {
            $this->batchWeightService->recalculateBatchWeight($newBatchId, BatchWeightCause::MOVEMENT_IN, $weighingDateObj);
        }

        return new UpsertCaravanResultDTO('updated', $entity->getId(), $warnings);
    }

    private function handleTransfer(CaravanEntity $entity, int $newCompanyId, RegisterCaravanDTO $dto, ?AnimalCategory $category): UpsertCaravanResultDTO
    {
        $warnings = [];
        $oldCompanyId = $entity->getCompanyId();
        $oldBatchId = $entity->getBatchId();
        $newWeight = $dto->entryWeight !== null ? (float) $dto->entryWeight : null;
        $newBatchId = $dto->batchId;

        // Actualizar datos y cambiar empresa
        $newEntity = new CaravanEntity(
            $entity->getId(),
            $entity->getIdentification(),
            (int) $dto->teeth,
            $newWeight,
            null,
            $dto->breedId,
            null,
            $dto->colorId,
            null,
            $dto->sex,
            null,
            null,
            $newBatchId,
            $newCompanyId,
            null,
            null,
            $entity->getReproductiveDetails(),
            $entity->getGestations()
        );

        [$catId, $subId] = $this->resolveCategoryIds($dto, $category);
        if ($catId !== null) {
            $newEntity->setCategoryId($catId);
        }
        if ($subId !== null) {
            $newEntity->setSubcategoryId($subId);
        }

        if ($newEntity->getSex() === AnimalSex::FEMALE) {
            $currentDetails = $entity->getReproductiveDetails();
            $isEmpty = $dto->isEmpty !== null ? $dto->isEmpty : ($currentDetails?->isEmpty() ?? true);
            $arrivalCategory = $currentDetails?->getArrivalCategory() ?? ($category ?? AnimalCategory::VACA);

            // A load never ends a pregnancy: a birth or a loss has its own flow.
            if ($newEntity->hasActiveGestation()) {
                if ($dto->isEmpty === true) {
                    $warnings[] = $this->pregnancyGuard->warningFor($newEntity);
                }
                $isEmpty = false;
            }

            $newEntity->recordFemaleDetails(new FemaleReproductiveDetails($isEmpty, $arrivalCategory));

            // Automatización Gestacional: Si está preñada y no tiene gestación activa, crear una
            if (!$isEmpty && !$newEntity->hasActiveGestation()) {
                $startDate = $dto->entryDate ?? date('Y-m-d');
                [$stage, $months] = $this->resolveGestationDetails($dto->gestationStage, $dto->gestationMonths);
                $newEntity->startNewGestation($startDate, $stage, $months);
            }
        }

        if ($newBatchId !== null) {
            $this->assertBatchTakes($newEntity, $newBatchId);
        }

        $breedBefore = $this->breedEditor->snapshot((int) $entity->getId());
        $savedEntity = $this->caravanRepository->save($newEntity);
        $this->breedEditor->afterBreedSaved((int) $savedEntity->getId(), $newCompanyId, $breedBefore);

        $weighingDateStr = $dto->entryDate ?? date('Y-m-d');
        $weighingDateObj = new \DateTime($weighingDateStr);
        $weightRecorded = false;
        // Record weight in caravan_weights
        if ($newWeight !== null) {
            ($this->recordCaravanWeightUseCase)(new \App\Application\DTOs\RecordCaravanWeightDTO(
                $savedEntity->getId(),
                $newWeight,
                $weighingDateStr,
                'Weight on transfer',
                \App\Core\Enums\WeighingTypeCode::ENTRY,
                source: \App\Core\Enums\WeighingSource::ENTRY
            ));
            $weightRecorded = true;
        }

        // Recalculate old Batch Weight (lost an animal)
        if ($oldBatchId !== null) {
            $this->batchWeightService->recalculateBatchWeight($oldBatchId, BatchWeightCause::MOVEMENT_OUT, $weighingDateObj);
        }

        // Recalculate new Batch Weight
        if ($newBatchId !== null && !$weightRecorded) {
            $this->batchWeightService->recalculateBatchWeight($newBatchId, BatchWeightCause::MOVEMENT_IN, $weighingDateObj);
        }

        // Registrar trazabilidad de transferencia
        if ($oldCompanyId) {
            $this->traceabilityService->recordTransfer($savedEntity, $oldCompanyId, $newCompanyId);
        }

        return new UpsertCaravanResultDTO('updated', $savedEntity->getId(), $warnings);
    }

    private function handleNewArrival(CaravanNumber $identification, int $activeCompanyId, RegisterCaravanDTO $dto, ?AnimalCategory $category): UpsertCaravanResultDTO
    {
        if ($dto->sex === null) {
            throw new \App\Core\Exceptions\DomainException("El campo 'sexo' es obligatorio para registrar una nueva caravana.");
        }

        $newWeight = $dto->entryWeight !== null ? (float) $dto->entryWeight : null;
        $newBatchId = $dto->batchId;

        $newEntity = new CaravanEntity(
            null,
            $identification,
            (int) $dto->teeth,
            $newWeight,
            null,
            $dto->breedId,
            null,
            $dto->colorId,
            null,
            $dto->sex,
            null,
            null,
            $newBatchId,
            $activeCompanyId
        );

        [$catId, $subId] = $this->resolveCategoryIds($dto, $category);
        if ($catId !== null) {
            $newEntity->setCategoryId($catId);
        }
        if ($subId !== null) {
            $newEntity->setSubcategoryId($subId);
        }

        if ($newEntity->getSex() === AnimalSex::FEMALE) {
            $isEmpty = $dto->isEmpty !== null ? $dto->isEmpty : true;
            $arrivalCategory = $category ?? AnimalCategory::VACA;
            $newEntity->recordFemaleDetails(new FemaleReproductiveDetails($isEmpty, $arrivalCategory));

            // Automatización Gestacional: Si está preñada y no tiene gestación activa, crear una
            if (!$isEmpty && !$newEntity->hasActiveGestation()) {
                $startDate = $dto->entryDate ?? date('Y-m-d');
                [$stage, $months] = $this->resolveGestationDetails($dto->gestationStage, $dto->gestationMonths);
                $newEntity->startNewGestation($startDate, $stage, $months);
            }
        }

        if ($newBatchId !== null) {
            $this->assertBatchTakes($newEntity, $newBatchId);
        }

        $savedEntity = $this->caravanRepository->save($newEntity);

        $weighingDateStr = $dto->entryDate ?? date('Y-m-d');
        $weighingDateObj = new \DateTime($weighingDateStr);
        $weightRecorded = false;
        // Record initial weight in caravan_weights
        if ($newWeight !== null) {
            ($this->recordCaravanWeightUseCase)(new \App\Application\DTOs\RecordCaravanWeightDTO(
                $savedEntity->getId(),
                $newWeight,
                $weighingDateStr,
                'Initial weight on arrival',
                \App\Core\Enums\WeighingTypeCode::ENTRY,
                source: \App\Core\Enums\WeighingSource::ENTRY
            ));
            $weightRecorded = true;
        }

        // Recalculate Batch Weight: the animal joins the set.
        if ($newBatchId !== null && !$weightRecorded) {
            $this->batchWeightService->recalculateBatchWeight($newBatchId, BatchWeightCause::MOVEMENT_IN, $weighingDateObj);
        }

        // Registrar trazabilidad de llegada inicial
        $this->traceabilityService->recordInitialArrival($savedEntity, $activeCompanyId, $dto->farmId);

        return new UpsertCaravanResultDTO('created', $savedEntity->getId());
    }

    /**
     * Resolve category and subcategory IDs from DTO or legacy string/enum.
     *
     * @return array{0: ?int, 1: ?int}
     */
    private function resolveCategoryIds(RegisterCaravanDTO $dto, ?AnimalCategory $category): array
    {
        $catId = $dto->categoryId;
        $subId = $dto->subcategoryId;

        if ($catId !== null) {
            return [$catId, $subId];
        }

        $catCode = null;
        if ($category !== null) {
            $catCode = strtoupper($category->value);
        } elseif (!empty($dto->category)) {
            $catCode = strtoupper($dto->category);
        }

        if ($catCode !== null) {
            $codeMap = [
                'TERNERA' => 'TERNERO',
                'VACA_VACIA' => 'VACA',
                'VACA VACIA' => 'VACA',
            ];
            $searchCode = $codeMap[$catCode] ?? $catCode;
            $catEntity = $this->animalCategoryRepository->findByCode($searchCode);
            if ($catEntity) {
                $catId = $catEntity->getId();
            }
        }

        return [$catId, $subId];
    }

    /**
     * Resolve gestation stage and months: months determine the stage, a stage alone keeps no months.
     *
     * @return array{0: ?GestationStage, 1: ?float}
     */
    private function resolveGestationDetails(?string $stageStr, ?float $months): array
    {
        if ($months !== null) {
            $stage = GestationStage::fromMonths($months);
            return [$stage, $months];
        }

        if ($stageStr !== null && $stageStr !== '') {
            return [GestationStage::from($stageStr), null];
        }

        // Only "pregnant" was declared: no stage and no months are invented.
        return [null, null];
    }

    /**
     * The door of the batch the card puts the animal in, with the category it is saved with.
     *
     * @throws \App\Core\Exceptions\BatchDoesNotTakeCategoryException
     */
    private function assertBatchTakes(CaravanEntity $caravan, int $batchId): void
    {
        $batch = $this->batchRepository->findById($batchId);

        if ($batch !== null) {
            $this->entryGuard->assertEnters([$caravan], $batch, skipResident: false);
        }
    }
}
