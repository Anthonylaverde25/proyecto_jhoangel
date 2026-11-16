<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\CaravanEntity;
use App\Core\Enums\CategoryChangeCause;
use App\Core\Enums\CategoryChangeSource;
use App\Core\Interfaces\IAnimalCategoryRepository;

/**
 * A female that calves (live calf, calf born dead, or an abortion the user declares as a calving)
 * becomes a cow: Vaca · Rodeo General, with the event in her category history.
 *
 * Only a female that is not a cow yet changes: a cow keeps her category and subcategory (a
 * Plantel cow stays Plantel). Whether an abortion counts as a calving is the user's call, made
 * where the abortion is registered.
 */
final class FirstCalvingPromotion
{
    private const COW = 'VACA';
    private const COW_SUBCATEGORY = 'RODEO_GENERAL';

    public function __construct(
        private readonly IAnimalCategoryRepository $categories,
        private readonly CaravanRecategorizer $recategorizer
    ) {
    }

    public function promote(
        CaravanEntity $female,
        CategoryChangeCause $cause,
        string $occurredOn,
        ?int $gestationId,
        ?int $userId
    ): void {
        if ($this->isCow($female)) {
            return;
        }

        $cow = $this->categories->findByCode(self::COW);
        if ($cow === null || $cow->getId() === null) {
            return;
        }

        $subcategoryId = null;
        foreach ($this->categories->getSubcategoriesByCategoryId($cow->getId()) as $subcategory) {
            if (strtoupper((string) $subcategory->getCode()) === self::COW_SUBCATEGORY) {
                $subcategoryId = $subcategory->getId();
                break;
            }
        }

        $this->recategorizer->change(
            caravan: $female,
            toCategoryId: $cow->getId(),
            toSubcategoryId: $subcategoryId,
            cause: $cause,
            occurredOn: $occurredOn,
            source: CategoryChangeSource::GESTATION,
            sourceId: $gestationId,
            userId: $userId
        );
    }

    private function isCow(CaravanEntity $female): bool
    {
        $code = $female->getCategoryCode();
        if ($code !== null && $code !== '') {
            return strtoupper($code) === self::COW;
        }

        $categoryId = $female->getCategoryId();

        return $categoryId !== null && $categoryId === $this->categories->findByCode(self::COW)?->getId();
    }
}
