<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Entities\BatchTypeEntity;
use App\Core\Entities\CaravanEntity;
use App\Core\Enums\AnimalSex;
use App\Core\ValueObjects\AcceptedCategory;

/**
 * Whether a batch type receives an animal of a category (subcategory and sex), as the catalog
 * `batch_type_categories` says (mirrors `batchAccepts` of the frontend).
 *
 *  - A type with no categories (Operativo, Destete…) is general: it receives any.
 *  - A type receives the rows it names; a row without subcategory takes the whole category and a
 *    row without sex takes both sexes ("Ternero en Recría Macho" names Ternero, male only).
 *  - A subcategory some type claims for itself is not received by the types that take the whole
 *    category: Vaquillona / Reposición goes to "Vientres de Reposición", never to the commercial
 *    "Vaquillonas de Recría", because replacement and commercial heifers are never mixed.
 *  - A type the catalog does not describe is not refused: nothing says it is wrong.
 *
 * The rule is checked when an animal ENTERS a batch. An animal whose category changes inside its
 * batch is not moved nor refused: it is reported as out of its batch type.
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

    /**
     * @param AnimalSex|null $sex null when unknown: the sex of a row is then not held against it
     */
    public function accepts(?int $batchTypeId, int $categoryId, ?int $subcategoryId, ?AnimalSex $sex = null): bool
    {
        $type = $batchTypeId !== null ? ($this->typesById[$batchTypeId] ?? null) : null;

        if ($type === null || $type->getAcceptedCategories() === []) {
            return true;
        }

        $rows = array_filter(
            $type->getAcceptedCategories(),
            fn (AcceptedCategory $accepted) => $accepted->categoryId === $categoryId
                && ($accepted->sex === null || $sex === null || $accepted->sex === $sex)
        );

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

    /**
     * The animal as it is today. An animal without category is not refused: nothing says it is
     * wrong (it is reported as missing its category elsewhere).
     */
    public function acceptsCaravan(?int $batchTypeId, CaravanEntity $caravan): bool
    {
        $categoryId = $caravan->getCategoryId();

        return $categoryId === null
            || $this->accepts($batchTypeId, $categoryId, $caravan->getSubcategoryId(), $caravan->getSex());
    }

    /** Whether the type names the categories it receives (a general type does not). */
    public function isRestricted(?int $batchTypeId): bool
    {
        $type = $batchTypeId !== null ? ($this->typesById[$batchTypeId] ?? null) : null;

        return $type !== null && $type->getAcceptedCategories() !== [];
    }

    /** The name of the type, for the message that refuses it. */
    public function typeName(?int $batchTypeId): string
    {
        return $batchTypeId !== null && isset($this->typesById[$batchTypeId])
            ? $this->typesById[$batchTypeId]->getName()
            : 'su tipo';
    }
}
