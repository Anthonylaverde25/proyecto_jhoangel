<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\ActivityEntity;
use App\Core\Entities\BatchEntity;
use App\Core\Interfaces\IActivityRepository;
use App\Core\Entities\CaravanEntity;
use App\Core\Enums\CategoryChangeCause;
use App\Core\Enums\CategoryChangeSource;
use App\Core\Interfaces\IAnimalCategoryRepository;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Services\AnimalCategoryTextResolver;
use App\Core\Services\ReplacementOnFatteningPolicy;

/**
 * Applies ReplacementOnFatteningPolicy on every path that moves animals: a replacement heifer that
 * lands in an Invernada batch keeps her category and loses the replacement subcategory, with the
 * event in her category history. It also answers, before anything moves, which animals of a
 * planned movement will change, so the screen can tell the user and ask for confirmation.
 */
final class ReplacementReleaseOnFattening
{
    /** @var array<int, ?BatchEntity> */
    private array $batches = [];

    /** @var array<int, array<int, array{code: string, name: string}>> category id => subcategory id => code and name */
    private array $subcategories = [];

    /** @var array<int, ActivityEntity>|null by id */
    private ?array $activities = null;

    public function __construct(
        private readonly ICaravanRepository $caravanRepository,
        private readonly IBatchRepository $batchRepository,
        private readonly IActivityRepository $activityRepository,
        private readonly IAnimalCategoryRepository $categoryRepository,
        private readonly CaravanRecategorizer $recategorizer,
        private readonly ReplacementReleaseLog $log,
        private readonly ReplacementOnFatteningPolicy $policy = new ReplacementOnFatteningPolicy()
    ) {
    }

    /**
     * The animals of a planned movement that will stop being replacement.
     *
     * Each move names the caravan and its destination: an existing batch, or the activity of a
     * batch that will be created with the movement (and its name). When the movement also declares
     * the category the animal will take (a transfer or a weaning that reclassifies), that declared
     * pair is the one checked instead of the current one.
     *
     * @param list<array{caravan_id: int, target_batch_id?: ?int, target_activity_id?: ?int, target_batch_name?: ?string, target_category_id?: ?int, target_subcategory_id?: ?int}> $moves
     * @return list<array{caravan_id: int, identification: string, from_label: string, to_label: string, target_batch_id: ?int, target_batch_name: string, target_activity_name: string}>
     */
    public function preview(array $moves): array
    {
        $rows = [];

        foreach ($moves as $move) {
            $caravan = $this->caravanRepository->findById((int) $move['caravan_id']);
            $destination = $this->destination($move);

            if ($caravan === null || $destination === null || ($destination['batch_id'] !== null && $caravan->getBatchId() === $destination['batch_id'])) {
                continue;
            }

            $declaresPair = array_key_exists('target_category_id', $move) && $move['target_category_id'] !== null;
            $categoryId = $declaresPair ? (int) $move['target_category_id'] : $caravan->getCategoryId();
            $subcategoryId = $declaresPair ? ($move['target_subcategory_id'] ?? null) : $caravan->getSubcategoryId();

            if ($categoryId === null || !$this->policy->releases($this->subcategoryCode($categoryId, $subcategoryId), $destination['activity_code'])) {
                continue;
            }

            $category = $this->categoryRepository->findById($categoryId);
            $categoryName = $category?->getName() ?? (string) $caravan->getCategoryName();
            $subcategoryName = $this->subcategoryName($categoryId, $subcategoryId);

            $rows[] = [
                'caravan_id' => (int) $caravan->getId(),
                'identification' => $caravan->label(),
                'from_label' => AnimalCategoryTextResolver::labelOf($categoryName, $subcategoryName),
                'to_label' => $categoryName,
                'target_batch_id' => $destination['batch_id'],
                'target_batch_name' => $destination['batch_name'],
                'target_activity_name' => $destination['activity_name'],
            ];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $move
     * @return array{batch_id: ?int, batch_name: string, activity_code: ?string, activity_name: string}|null
     */
    private function destination(array $move): ?array
    {
        if (($move['target_batch_id'] ?? null) !== null) {
            $batch = $this->batch((int) $move['target_batch_id']);

            return $batch === null ? null : [
                'batch_id' => (int) $batch->getId(),
                'batch_name' => $batch->getName(),
                'activity_code' => $batch->getActivityCode(),
                'activity_name' => (string) $batch->getActivityName(),
            ];
        }

        if (($move['target_activity_id'] ?? null) === null) {
            return null;
        }

        $this->activities ??= array_column(
            array_map(fn ($activity) => ['id' => $activity->getId(), 'activity' => $activity], $this->activityRepository->findAll()),
            'activity',
            'id'
        );
        $activity = $this->activities[(int) $move['target_activity_id']] ?? null;

        return $activity === null ? null : [
            'batch_id' => null,
            'batch_name' => trim((string) ($move['target_batch_name'] ?? '')) !== '' ? trim((string) $move['target_batch_name']) : 'Lote nuevo',
            'activity_code' => $activity->getCode(),
            'activity_name' => $activity->getName(),
        ];
    }

    /**
     * After the caravan moved to the batch: drops the replacement subcategory when the batch is
     * fattening. `$caravan` is the entity read BEFORE the move (it still says what she was).
     * Narrow write: only the category pair, never a full save over columns the move just wrote.
     *
     * @return bool whether the subcategory was released
     */
    public function release(
        CaravanEntity $caravan,
        int $targetBatchId,
        string $occurredOn,
        CategoryChangeSource $source,
        ?int $sourceId,
        ?int $userId,
        ?string $notes = null
    ): bool {
        $batch = $this->batch($targetBatchId);
        $categoryId = $caravan->getCategoryId();

        if ($batch === null || $categoryId === null) {
            return false;
        }

        $code = $caravan->getSubcategoryCode() ?? $this->subcategoryCode($categoryId, $caravan->getSubcategoryId());
        if (!$this->policy->releases($code, $batch->getActivityCode())) {
            return false;
        }

        $this->recategorizer->reclassify(
            caravan: $caravan,
            toCategoryId: $categoryId,
            toSubcategoryId: null,
            cause: CategoryChangeCause::SENT_TO_FATTENING,
            occurredOn: substr($occurredOn, 0, 10),
            source: $source,
            sourceId: $sourceId,
            userId: $userId,
            notes: $notes ?? $batch->getName()
        );

        $categoryName = (string) $caravan->getCategoryName();
        $this->log->add([
            'caravan_id' => (int) $caravan->getId(),
            'identification' => $caravan->label(),
            'from_label' => AnimalCategoryTextResolver::labelOf($categoryName, $caravan->getSubcategoryName()),
            'to_label' => $categoryName,
            'target_batch_id' => (int) $batch->getId(),
            'target_batch_name' => $batch->getName(),
            'target_activity_name' => (string) $batch->getActivityName(),
        ]);

        return true;
    }

    /**
     * Records a declared pair that lost its replacement subcategory on the way in (a transfer or a
     * weaning that reclassifies into Invernada), so the user is asked about it like any other.
     */
    public function recordDeclaredRelease(CaravanEntity $caravan, int $categoryId, ?int $declaredSubcategoryId, int $targetBatchId): void
    {
        $batch = $this->batch($targetBatchId);
        if ($batch === null || $declaredSubcategoryId === null || $this->subcategoryIn($categoryId, $declaredSubcategoryId, $targetBatchId) !== null) {
            return;
        }

        $categoryName = $this->categoryRepository->findById($categoryId)?->getName() ?? (string) $caravan->getCategoryName();
        $this->log->add([
            'caravan_id' => (int) $caravan->getId(),
            'identification' => $caravan->label(),
            'from_label' => AnimalCategoryTextResolver::labelOf($categoryName, $this->subcategoryName($categoryId, $declaredSubcategoryId)),
            'to_label' => $categoryName,
            'target_batch_id' => (int) $batch->getId(),
            'target_batch_name' => $batch->getName(),
            'target_activity_name' => (string) $batch->getActivityName(),
        ]);
    }

    /**
     * The subcategory a declared pair keeps once it lands in the batch: the replacement one is
     * dropped in an Invernada batch, any other is kept.
     */
    public function subcategoryIn(int $categoryId, ?int $subcategoryId, int $targetBatchId): ?int
    {
        if ($subcategoryId === null) {
            return null;
        }

        $batch = $this->batch($targetBatchId);

        return $batch !== null && $this->policy->releases($this->subcategoryCode($categoryId, $subcategoryId), $batch->getActivityCode())
            ? null
            : $subcategoryId;
    }

    private function batch(int $id): ?BatchEntity
    {
        if (!array_key_exists($id, $this->batches)) {
            $this->batches[$id] = $this->batchRepository->findById($id);
        }

        return $this->batches[$id];
    }

    private function subcategoryCode(int $categoryId, ?int $subcategoryId): ?string
    {
        return $subcategoryId !== null ? ($this->subcategoriesOf($categoryId)[$subcategoryId]['code'] ?? null) : null;
    }

    private function subcategoryName(int $categoryId, ?int $subcategoryId): ?string
    {
        return $subcategoryId !== null ? ($this->subcategoriesOf($categoryId)[$subcategoryId]['name'] ?? null) : null;
    }

    /** @return array<int, array{code: string, name: string}> */
    private function subcategoriesOf(int $categoryId): array
    {
        if (!isset($this->subcategories[$categoryId])) {
            $this->subcategories[$categoryId] = [];
            foreach ($this->categoryRepository->getSubcategoriesByCategoryId($categoryId) as $subcategory) {
                if ($subcategory->getId() !== null) {
                    $this->subcategories[$categoryId][$subcategory->getId()] = [
                        'code' => $subcategory->getCode(),
                        'name' => $subcategory->getName(),
                    ];
                }
            }
        }

        return $this->subcategories[$categoryId];
    }
}
