<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Enums\AnimalSex;
use App\Core\Interfaces\IAnimalCategoryRepository;

/**
 * "Vaquillona / Vaquillona de Reposición": how the messages name a category and subcategory pair.
 * Shared by weaning and transfer orders so both refuse a batch with the same words. A category of
 * both sexes (Ternero) carries the sex when it is given: "Ternero hembra".
 */
final class CategoryPairNamer
{
    public function __construct(private readonly IAnimalCategoryRepository $categoryRepository)
    {
    }

    public function name(int $categoryId, ?int $subcategoryId, ?AnimalSex $sex = null): string
    {
        $category = $this->categoryRepository->findById($categoryId);

        if ($category === null) {
            return 'esa categoría';
        }

        $sexSuffix = $sex !== null && !in_array($category->getSex(), ['M', 'H'], true)
            ? ($sex === AnimalSex::MALE ? ' macho' : ' hembra')
            : '';

        if ($subcategoryId !== null) {
            foreach ($this->categoryRepository->getSubcategoriesByCategoryId($categoryId) as $sub) {
                if ($sub->getId() === $subcategoryId) {
                    return "{$category->getName()}{$sexSuffix} / {$sub->getName()}";
                }
            }
        }

        return $category->getName() . $sexSuffix;
    }
}
