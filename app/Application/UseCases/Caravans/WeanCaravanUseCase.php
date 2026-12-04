<?php

declare(strict_types=1);

namespace App\Application\UseCases\Caravans;

use App\Application\DTOs\WeanCaravanDTO;
use App\Application\Services\CaravanRecategorizer;
use App\Application\Services\ReplacementReleaseOnFattening;
use App\Application\UseCases\Batches\CreateBatchUseCase;
use App\Core\Entities\CaravanMovementEntity;
use App\Core\Enums\BatchWeightCause;
use App\Core\Enums\CategoryChangeCause;
use App\Core\Enums\CategoryChangeSource;
use App\Core\Exceptions\DomainException;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\ICaravanLineageRepository;
use App\Core\Interfaces\ICaravanMovementRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\ICaravanWeightRepository;
use App\Core\Interfaces\ICompanyRepository;
use App\Core\Interfaces\IFarmRepository;
use App\Core\Enums\WeighingSource;
use App\Core\Enums\WeighingTypeCode;
use App\Core\Services\BatchWeightService;
use App\Core\Services\CaravanWeighingRecorder;
use App\Core\ValueObjects\WeighingReading;
use Illuminate\Support\Facades\DB;

/**
 * Weans one calf: it stops nursing, moves to its weaning batch with a WEANING movement, may change
 * category — recorded in its category history, pointing at the weaning order — and may record its
 * weaning weight.
 *
 * It is the last step of every weaning, and every weaning reaches it through the DEST-01
 * processing — a scanned sheet, an order executed from the screen or a registered weaning.
 */
final class WeanCaravanUseCase
{
    public function __construct(
        private readonly ICaravanLineageRepository $lineageRepository,
        private readonly ICaravanRepository $caravanRepository,
        private readonly CaravanWeighingRecorder $weighingRecorder,
        private readonly ICaravanMovementRepository $movementRepository,
        private readonly IBatchRepository $batchRepository,
        private readonly IFarmRepository $farmRepository,
        private readonly ICompanyRepository $companyRepository,
        private readonly BatchWeightService $batchWeightService,
        private readonly CreateBatchUseCase $createBatchUseCase,
        private readonly CaravanRecategorizer $recategorizer,
        private readonly ReplacementReleaseOnFattening $replacementRelease,
        private readonly ICaravanWeightRepository $weightRepository
    ) {
    }

    /**
     * @param bool $recalculateTargetWeight false when the caller weans a whole troop and
     *        recalculates each batch once at the end, instead of once per calf
     * @return int the id of the WEANING movement that records it
     *
     * @throws DomainException
     */
    public function __invoke(WeanCaravanDTO $dto, bool $recalculateTargetWeight = true): int
    {
        return DB::transaction(function () use ($dto, $recalculateTargetWeight): int {
            $targetBatchId = $dto->targetBatchId;
            if ($dto->newBatch !== null) {
                $batchEntity = ($this->createBatchUseCase)($dto->newBatch);
                $targetBatchId = $batchEntity->getId();
            }

            if (!$targetBatchId) {
                throw new DomainException('No se especificó un lote de destino válido para el destete.');
            }

            // 1. Validate lineage
            $lineage = $this->lineageRepository->findByCaravanId($dto->caravanId);
            if ($lineage === null) {
                throw new DomainException('No se encontró registro de linaje para la caravana especificada.');
            }

            if (!$lineage->isNursing()) {
                throw new DomainException('La caravana ya se encuentra destetada.');
            }

            // 2. Validate offspring caravan
            $calf = $this->caravanRepository->findById($dto->caravanId);
            if ($calf === null) {
                throw new DomainException('No se encontró la caravana de la cría.');
            }

            // 3. Get RENSPA from target batch farm
            $batch = $this->batchRepository->findById($targetBatchId);
            if ($batch === null) {
                throw new DomainException('Lote de destino no encontrado.');
            }

            $renspa = '';
            $farmId = $batch->getFarmId();
            if ($farmId !== null) {
                $renspa = $this->farmRepository->findById($farmId)?->getRenspa() ?? '';
            } elseif ($calf->getCompanyId() !== null) {
                $renspa = $this->companyRepository->findById($calf->getCompanyId())?->getRenspa() ?? '';
            }

            // 4. End the time at foot as a weaning: the fact lives on the calf, with its day and kind.
            $this->lineageRepository->wean($dto->caravanId, substr($dto->weaningDate, 0, 10), $dto->weaningType);

            // 5. Move the calf (origin batch read before it changes) and, when a new category was
            // decided, reclassify it whole: a new category without subcategory clears the old one.
            $fromBatchId = $calf->getBatchId();

            $targetCategoryId = $dto->newCategoryId;
            if ($targetCategoryId === null) {
                if ($dto->newCategory !== null) {
                    $searchCode = strtoupper($dto->newCategory);
                    $codeMap = [
                        'TERNERA' => 'TERNERO',
                        'VACA_VACIA' => 'VACA',
                        'VACA VACIA' => 'VACA',
                    ];
                    $searchCode = $codeMap[$searchCode] ?? $searchCode;
                    $targetCategoryId = \App\Models\AnimalCategory::where('code', $searchCode)->value('id');
                } elseif ($calf->getCategoryId() === null) {
                    $targetCategoryId = \App\Models\AnimalCategory::where('code', 'TERNERO')->value('id');
                }
            }

            if ($targetCategoryId !== null && $this->recategorizer !== null) {
                $refusals = $this->recategorizer->refusals([$dto->caravanId => (int) $targetCategoryId]);
                if (isset($refusals[$dto->caravanId])) {
                    throw new DomainException($refusals[$dto->caravanId]);
                }
            }

            $this->caravanRepository->updateBatchAndCategory($dto->caravanId, $targetBatchId, null);

            // The change goes to the calf's category history, as a management decision taken at
            // weaning. Narrow write: the batch of this caravan was already written above.
            if ($targetCategoryId !== null) {
                if ($dto->newCategoryId !== null) {
                    $this->replacementRelease->recordDeclaredRelease($calf, (int) $targetCategoryId, $dto->newSubcategoryId, (int) $targetBatchId);
                }

                $this->recategorizer->reclassify(
                    caravan: $calf,
                    toCategoryId: (int) $targetCategoryId,
                    // A Vaquillona / Reposición weaned into Invernada keeps only the category.
                    toSubcategoryId: $dto->newCategoryId !== null && $dto->newSubcategoryId !== null
                        ? $this->replacementRelease->subcategoryIn((int) $targetCategoryId, $dto->newSubcategoryId, (int) $targetBatchId)
                        : null,
                    cause: CategoryChangeCause::MANAGEMENT_DECISION,
                    occurredOn: substr($dto->weaningDate, 0, 10),
                    source: CategoryChangeSource::WEANING,
                    sourceId: $dto->weaningOrderId,
                    userId: $dto->userId,
                    notes: implode(' · ', array_filter([$dto->weaningOrderCode, $batch->getName()]))
                );
            }

            $weaningDate = new \DateTime($dto->weaningDate);

            // 6. Record the weaning weight; a weaning loaded late joins the history without displacing
            // a later current weight. Declared not weighed, the calf keeps a later weight if it has
            // one, never its birth weight.
            if ($dto->weaningWeight === null) {
                $this->weightRepository->retireBirthWeightAsCurrent($dto->caravanId);
            } else {
                $this->weighingRecorder->record($dto->caravanId, WeighingReading::typical(
                    $dto->weaningWeight,
                    $weaningDate,
                    WeighingTypeCode::WEANING,
                    WeighingSource::WEANING,
                    $dto->notes ?? 'Weaning weight'
                ));
            }

            // 7. Record CaravanMovement of type WEANING
            $movement = $this->movementRepository->save(new CaravanMovementEntity(
                id: null,
                caravanId: $dto->caravanId,
                companyId: $calf->getCompanyId(),
                renspa: $renspa,
                type: 'WEANING',
                movementDate: $weaningDate,
                observations: $dto->notes ?? ($fromBatchId === $targetBatchId
                    ? 'Destetado en su lote: ' . $batch->getName()
                    : 'Destetado y movido al lote: ' . $batch->getName()),
                fromBatchId: $fromBatchId,
                toBatchId: $targetBatchId
            ));

            // 8. Recalculate average weight of the target batch. A calf weaned where it stands
            // changes no composition.
            if ($recalculateTargetWeight && $fromBatchId !== $targetBatchId) {
                $this->batchWeightService->recalculateBatchWeight($targetBatchId, BatchWeightCause::MOVEMENT_IN);
            }

            return (int) $movement->getId();
        });
    }
}
