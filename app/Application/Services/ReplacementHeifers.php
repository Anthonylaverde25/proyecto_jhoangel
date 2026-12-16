<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Enums\AnimalSex;
use App\Core\Exceptions\DomainException;
use App\Core\Interfaces\IAnimalCategoryRepository;
use App\Core\Interfaces\IBatchTypeRepository;
use App\Core\Services\BatchCategoryFit;
use App\Core\Services\HeiferDestinationPolicy;
use App\Core\ValueObjects\Place\PlaceBatch;

/** Vaquillona / Reposición as the catalog has it, and the batch type that receives her. */
final class ReplacementHeifers
{
    /** @var array{category_id: int, subcategory_id: int, min_weight: ?float}|null */
    private ?array $category = null;

    public function __construct(
        private readonly IAnimalCategoryRepository $categories,
        private readonly IBatchTypeRepository $batchTypes,
    ) {
    }

    /** @return array{category_id: int, subcategory_id: int, min_weight: ?float} */
    public function category(): array
    {
        return $this->find() ?? throw new DomainException('El catálogo no tiene la subcategoría Vaquillona de Reposición.');
    }

    /** From what weight the catalog takes a heifer as replacement, in kg. */
    public function minimumWeight(): ?float
    {
        return $this->find()['min_weight'] ?? null;
    }

    /** @return array{category_id: int, subcategory_id: int, min_weight: ?float}|null */
    private function find(): ?array
    {
        if ($this->category !== null) {
            return $this->category;
        }
        $heifer = $this->categories->findByCode(HeiferDestinationPolicy::HEIFER);
        foreach ($heifer !== null ? $this->categories->getSubcategoriesByCategoryId((int) $heifer->getId()) : [] as $sub) {
            if ($sub->getCode() === HeiferDestinationPolicy::REPLACEMENT) {
                return $this->category = ['category_id' => (int) $heifer->getId(), 'subcategory_id' => (int) $sub->getId(), 'min_weight' => $sub->getTargetWeightMin()];
            }
        }

        return null;
    }

    /**
     * The type the batch takes once those heifers are replacement: only when its own does not
     * receive them and every animal that stays fits in the replacement one. Null: it keeps its type.
     *
     * @param list<int> $heiferIds the ones that become replacement
     * @param list<int> $leavingIds animals that leave the batch
     */
    public function typeAfter(PlaceBatch $batch, array $heiferIds, array $leavingIds = []): ?int
    {
        $target = $this->batchTypes->findByCode(HeiferDestinationPolicy::REPLACEMENT_TYPE);
        if ($target === null || $batch->activityCode !== 'RECRIA' || $batch->batchTypeId === null || $batch->batchTypeId === $target->getId()) {
            return null;
        }
        ['category_id' => $categoryId, 'subcategory_id' => $subcategoryId] = $this->category();
        $fit = new BatchCategoryFit($this->batchTypes->findAllActiveWithAcceptedCategories());
        if ($fit->accepts($batch->batchTypeId, $categoryId, $subcategoryId, AnimalSex::FEMALE)) {
            return null;
        }

        foreach ($batch->animals as $animal) {
            if (in_array($animal->id, $leavingIds, true)) {
                continue;
            }
            $becomes = in_array($animal->id, $heiferIds, true);
            if (!$becomes && ($animal->categoryId === null
                || !$fit->accepts($target->getId(), $animal->categoryId, $animal->subcategoryId, $animal->female ? AnimalSex::FEMALE : AnimalSex::MALE))) {
                return null;
            }
        }

        return $target->getId();
    }
}
