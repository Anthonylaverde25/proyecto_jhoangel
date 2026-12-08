<?php

declare(strict_types=1);

namespace App\Application\UseCases\Batches;

use App\Application\Services\BatchEntryGuard;
use App\Application\Services\CategoryPairNamer;
use App\Core\Entities\BatchEntity;
use App\Core\Entities\CaravanEntity;
use App\Core\Interfaces\IAnimalCategoryRepository;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IBatchTypeRepository;
use App\Core\Interfaces\ICaravanRepository;

/**
 * The animals out of their batch type: in a batch whose type does not receive their category or
 * sex today, because the category changed inside the batch (calves that became novillitos, a
 * novillito that became novillo) or the animal entered before the rule existed. A pending to
 * resolve by moving them, never a refusal. One flat row per animal, with the own active batches
 * that would receive it.
 */
final class ListAnimalsOutOfBatchTypeUseCase
{
    public function __construct(
        private readonly ICaravanRepository $caravanRepository,
        private readonly IBatchRepository $batchRepository,
        private readonly IBatchTypeRepository $batchTypeRepository,
        private readonly IAnimalCategoryRepository $categoryRepository,
        private readonly BatchEntryGuard $entryGuard
    ) {
    }

    /**
     * @return list<array{
     *     caravan_id: int,
     *     identification: string,
     *     sex: string,
     *     category_id: ?int,
     *     category: string,
     *     batch_id: int,
     *     batch_name: string,
     *     batch_type_name: string,
     *     batches_that_receive_it: list<array{id: int, name: string}>
     * }>
     */
    public function __invoke(int $companyId, ?int $batchId = null): array
    {
        $fit = $this->entryGuard->fit();
        $restricted = [];
        foreach ($this->batchTypeRepository->findAllActiveWithAcceptedCategories() as $type) {
            if ($fit->isRestricted($type->getId())) {
                $restricted[] = (int) $type->getId();
            }
        }

        $batches = [];
        foreach ($this->batchRepository->findAll(null, 'own') as $batch) {
            if ($batch->isActive() && $batch->getId() !== null) {
                $batches[(int) $batch->getId()] = $batch;
            }
        }

        $namer = new CategoryPairNamer($this->categoryRepository);
        $rows = [];

        foreach ($this->caravanRepository->findResidentsInBatchTypes($companyId, $restricted) as $caravan) {
            $batch = $batches[(int) $caravan->getBatchId()] ?? null;

            if ($batch === null || ($batchId !== null && $batch->getId() !== $batchId)
                || $caravan->getCategoryId() === null || $fit->acceptsCaravan($batch->getBatchTypeId(), $caravan)) {
                continue;
            }

            $rows[] = [
                'caravan_id' => (int) $caravan->getId(),
                'identification' => $caravan->label(),
                'sex' => $caravan->getSex()->value,
                'category_id' => $caravan->getCategoryId(),
                'category' => $namer->name((int) $caravan->getCategoryId(), $caravan->getSubcategoryId(), $caravan->getSex()),
                'batch_id' => (int) $batch->getId(),
                'batch_name' => $batch->getName(),
                'batch_type_name' => $fit->typeName($batch->getBatchTypeId()),
                'batches_that_receive_it' => $this->receivers($caravan, $batches, $batch),
            ];
        }

        return $rows;
    }

    /**
     * The own active batches of a type that names the animal's category (a general batch receives
     * anything and says nothing about where it belongs).
     *
     * @param array<int, BatchEntity> $batches
     * @return list<array{id: int, name: string}>
     */
    private function receivers(CaravanEntity $caravan, array $batches, BatchEntity $current): array
    {
        $fit = $this->entryGuard->fit();
        $receivers = [];

        foreach ($batches as $id => $batch) {
            if ($id === $current->getId() || !$fit->isRestricted($batch->getBatchTypeId())
                || !$fit->acceptsCaravan($batch->getBatchTypeId(), $caravan)) {
                continue;
            }

            $receivers[] = ['id' => $id, 'name' => $batch->getName()];
        }

        return $receivers;
    }
}
