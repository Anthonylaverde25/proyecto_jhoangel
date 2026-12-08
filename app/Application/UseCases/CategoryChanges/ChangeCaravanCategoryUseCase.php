<?php

declare(strict_types=1);

namespace App\Application\UseCases\CategoryChanges;

use App\Application\DTOs\ChangeCaravanCategoryDTO;
use App\Application\Services\BatchEntryGuard;
use App\Application\Services\CaravanBatchMover;
use App\Application\Services\CaravanRecategorizer;
use App\Application\Services\MotherCalfSeparation;
use App\Application\Services\CategoryChangeGuard;
use App\Core\Entities\AnimalCategoryEntity;
use App\Core\Entities\BatchEntity;
use App\Core\Entities\CaravanEntity;
use App\Core\Exceptions\ChangeCaravanCategoryException;
use App\Core\Interfaces\IAnimalCategoryRepository;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\ICaravanCastrationRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\ValueObjects\TerminalBatchTypes;
use Illuminate\Support\Facades\DB;

/**
 * Changes the category of one or more caravans by hand (owner's decision or load correction).
 * Every animal is checked first and nothing is saved while one is refused; each change goes through
 * the recategorizer, so it lands in the caravan's category history.
 *
 * The batch: a change inside a batch is never refused. With a target batch the animals move there
 * in the same step (through the door of that batch, with their new category); without it each
 * result says whether the batch still receives the animal, so the screen and the AI can offer one.
 */
final class ChangeCaravanCategoryUseCase
{
    public function __construct(
        private readonly ICaravanRepository $caravanRepository,
        private readonly IAnimalCategoryRepository $categoryRepository,
        private readonly ICaravanCastrationRepository $castrationRepository,
        private readonly CaravanRecategorizer $recategorizer,
        private readonly CategoryChangeGuard $guard,
        private readonly IBatchRepository $batchRepository,
        private readonly CaravanBatchMover $mover,
        private readonly BatchEntryGuard $entryGuard,
        private readonly MotherCalfSeparation $separation
    ) {
    }

    /**
     * @return list<array{
     *     caravan_id: int,
     *     identification: string,
     *     from_category_name: ?string,
     *     from_subcategory_name: ?string,
     *     to_category_name: string,
     *     to_subcategory_name: ?string,
     *     changed: bool,
     *     batch_id: ?int,
     *     batch_name: ?string,
     *     moved: bool,
     *     fits_batch: bool
     * }>
     *
     * @throws ChangeCaravanCategoryException
     */
    public function __invoke(ChangeCaravanCategoryDTO $dto): array
    {
        return DB::transaction(function () use ($dto): array {
            $target = $this->categoryRepository->findById($dto->categoryId);
            if ($target === null) {
                throw ChangeCaravanCategoryException::on('category_id', 'La categoría elegida no existe.');
            }

            $targetSubcategoryName = $this->subcategoryName($target, $dto->subcategoryId);
            if ($dto->subcategoryId !== null && $targetSubcategoryName === null) {
                throw ChangeCaravanCategoryException::on('subcategory_id', "La subcategoría no pertenece a {$target->getName()}.");
            }

            if ($dto->occurredOn > date('Y-m-d')) {
                throw ChangeCaravanCategoryException::on('occurred_on', 'La fecha no puede ser futura.');
            }

            $targetBatch = $dto->targetBatchId !== null ? $this->targetBatch($dto) : null;

            $serviceBulls = $this->castrationRepository->activeServiceBulls($dto->caravanIds);

            $errors = [];
            $caravans = [];
            foreach ($dto->caravanIds as $index => $caravanId) {
                $caravan = $this->caravanRepository->findById($caravanId);
                if ($caravan === null || $caravan->getCompanyId() !== $dto->companyId) {
                    $errors["caravan_ids.{$index}"] = ['La caravana no existe o no pertenece a la empresa.'];
                    continue;
                }

                $refusal = $this->guard->refusal($caravan, $target, $dto->cause, $dto->occurredOn, $serviceBulls[$caravanId] ?? null);
                if ($refusal !== null) {
                    $errors["caravan_ids.{$index}"] = ["{$caravan->label()}: {$refusal}."];
                    continue;
                }

                $caravans[] = $caravan;
            }

            if ($errors !== []) {
                throw ChangeCaravanCategoryException::many($errors);
            }

            $results = [];
            foreach ($caravans as $caravan) {
                $fromCategoryName = $caravan->getCategoryName();
                $fromSubcategoryName = $caravan->getSubcategoryName();
                $changed = $caravan->getCategoryId() !== $target->getId()
                    || $caravan->getSubcategoryId() !== $dto->subcategoryId;

                // A no-op for an animal already there: the others of the selection still change.
                $this->recategorizer->change(
                    caravan: $caravan,
                    toCategoryId: (int) $target->getId(),
                    toSubcategoryId: $dto->subcategoryId,
                    cause: $dto->cause,
                    occurredOn: $dto->occurredOn,
                    source: $dto->source,
                    sourceId: null,
                    userId: $dto->userId,
                    notes: $dto->notes
                );

                $results[(int) $caravan->getId()] = [
                    'caravan_id' => (int) $caravan->getId(),
                    'identification' => $caravan->label(),
                    'from_category_name' => $fromCategoryName,
                    'from_subcategory_name' => $fromSubcategoryName,
                    'to_category_name' => $target->getName(),
                    'to_subcategory_name' => $targetSubcategoryName,
                    'changed' => $changed,
                ];
            }

            // The animals as they are now, with their new category: what the batch door looks at.
            $changed = [];
            foreach (array_keys($results) as $caravanId) {
                $fresh = $this->caravanRepository->findById($caravanId);
                if ($fresh !== null) {
                    $changed[$caravanId] = $fresh;
                }
            }

            $moved = [];
            if ($targetBatch !== null) {
                $toMove = array_filter($changed, fn (CaravanEntity $c) => $c->getBatchId() !== $targetBatch->getId());
                if ($toMove !== []) {
                    // Parting a calf from its mother is weaning it: this step does not wean.
                    $this->separation->weanSeparated(
                        array_fill_keys(array_keys($toMove), MotherCalfSeparation::batch((int) $targetBatch->getId())),
                        $dto->occurredOn,
                        null
                    );
                    $this->mover->move(
                        $toMove,
                        $targetBatch,
                        new \DateTimeImmutable($dto->occurredOn),
                        'TRANSFER',
                        "Cambio de categoría a {$target->getName()}: pasa al lote {$targetBatch->getName()}",
                        $dto->userId
                    );
                    $moved = array_fill_keys(array_keys($toMove), true);
                }
            }

            return array_values(array_map(
                fn (array $result) => $result + $this->batchOf($changed[$result['caravan_id']] ?? null, $targetBatch, isset($moved[$result['caravan_id']])),
                $results
            ));
        });
    }

    private function subcategoryName(AnimalCategoryEntity $category, ?int $subcategoryId): ?string
    {
        if ($subcategoryId === null) {
            return null;
        }

        foreach ($this->categoryRepository->getSubcategoriesByCategoryId((int) $category->getId()) as $subcategory) {
            if ($subcategory->getId() === $subcategoryId) {
                return $subcategory->getName();
            }
        }

        return null;
    }

    /**
     * The batch the animals move to: an own, active batch of the company, never the death or the
     * exit batch (they have their own flows).
     *
     * @throws ChangeCaravanCategoryException
     */
    private function targetBatch(ChangeCaravanCategoryDTO $dto): BatchEntity
    {
        $batch = $this->batchRepository->findById((int) $dto->targetBatchId);

        if ($batch === null || !$batch->isOwn() || !$batch->isActive()
            || TerminalBatchTypes::contains($batch->getBatchTypeCode())) {
            throw ChangeCaravanCategoryException::on('target_batch_id', 'El lote destino no existe o no está activo.');
        }

        return $batch;
    }

    /**
     * Where the animal ends, and whether that batch receives it.
     *
     * @return array{batch_id: ?int, batch_name: ?string, moved: bool, fits_batch: bool}
     */
    private function batchOf(?CaravanEntity $caravan, ?BatchEntity $targetBatch, bool $moved): array
    {
        $batch = $moved ? $targetBatch : ($caravan?->getBatchId() !== null ? $this->batchRepository->findById((int) $caravan->getBatchId()) : null);

        return [
            'batch_id' => $batch?->getId(),
            'batch_name' => $batch?->getName(),
            'moved' => $moved,
            'fits_batch' => $caravan === null || $batch === null || $this->entryGuard->refusals([$caravan], $batch, skipResident: false) === [],
        ];
    }
}
