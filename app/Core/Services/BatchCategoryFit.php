<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Entities\BatchTypeEntity;

/**
 * Whether a batch type receives an animal of a category (and subcategory), as the catalog
 * `batch_type_categories` says (mirrors `batchAccepts` of the activity-transfer screen).
 *
 *  - A type with no categories (Operativo, Destete…) is general: it receives any.
 *  - A type receives the pairs it names; a row without subcategory takes the whole category.
 *  - A subcategory some type claims for itself is not received by the types that take the whole
 *    category: Vaquillona / Reposición goes to "Vientres de Reposición", never to the commercial
 *    "Recría Vaquillonas", because replacement and commercial heifers are never mixed.
 *  - A type the catalog does not describe is not refused: nothing says it is wrong.
 */
final class BatchCategoryFit
{
    /** @var array<int, BatchTypeEntity> */
    private array $typesById = [];

    /** @var array<string, true> "categoryId:subcategoryId" pairs some type receives by name */
    private array $claimed = [];

    /**
     * @param BatchTypeEntity[] $catalog the batch types of the company
     */
    public function __construct(array $catalog)
    {
        foreach ($catalog as $type) {
            if ($type->getId() === null) {
                continue;
            }

            $this->typesById[(int) $type->getId()] = $type;

            foreach ($type->getAcceptedCategories() as $accepted) {
                if ($accepted->subcategoryId !== null) {
                    $this->claimed["{$accepted->categoryId}:{$accepted->subcategoryId}"] = true;
                }
            }
        }
    }

    public function accepts(?int $batchTypeId, int $categoryId, ?int $subcategoryId): bool
    {
        $type = $batchTypeId !== null ? ($this->typesById[$batchTypeId] ?? null) : null;

        if ($type === null || $type->getAcceptedCategories() === []) {
            return true;
        }

        $rows = array_filter($type->getAcceptedCategories(), fn ($accepted) => $accepted->categoryId === $categoryId);

        if ($subcategoryId !== null) {
            foreach ($rows as $accepted) {
                if ($accepted->subcategoryId === $subcategoryId) {
                    return true;
                }
            }

            if (isset($this->claimed["{$categoryId}:{$subcategoryId}"])) {
                return false;
            }
        }

        foreach ($rows as $accepted) {
            if ($accepted->subcategoryId === null) {
                return true;
            }
        }

        return false;
    }

    /** The name of the type, for the message that refuses it. */
    public function typeName(?int $batchTypeId): string
    {
        return $batchTypeId !== null && isset($this->typesById[$batchTypeId])
            ? $this->typesById[$batchTypeId]->getName()
            : 'su tipo';
    }
}
