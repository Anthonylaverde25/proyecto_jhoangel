<?php

declare(strict_types=1);

namespace App\Application\UseCases\CategoryChanges;

use App\Application\DTOs\ChangeCaravanCategoryDTO;
use App\Application\Services\CaravanRecategorizer;
use App\Application\Services\CategoryChangeGuard;
use App\Core\Entities\AnimalCategoryEntity;
use App\Core\Exceptions\ChangeCaravanCategoryException;
use App\Core\Interfaces\IAnimalCategoryRepository;
use App\Core\Interfaces\ICaravanCastrationRepository;
use App\Core\Interfaces\ICaravanRepository;
use Illuminate\Support\Facades\DB;

/**
 * Changes the category of one or more caravans by hand (owner's decision or load correction).
 * Every animal is checked first and nothing is saved while one is refused; each change goes through
 * the recategorizer, so it lands in the caravan's category history.
 */
final class ChangeCaravanCategoryUseCase
{
    public function __construct(
        private readonly ICaravanRepository $caravanRepository,
        private readonly IAnimalCategoryRepository $categoryRepository,
        private readonly ICaravanCastrationRepository $castrationRepository,
        private readonly CaravanRecategorizer $recategorizer,
        private readonly CategoryChangeGuard $guard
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
     *     changed: bool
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

                $results[] = [
                    'caravan_id' => (int) $caravan->getId(),
                    'identification' => $caravan->label(),
                    'from_category_name' => $fromCategoryName,
                    'from_subcategory_name' => $fromSubcategoryName,
                    'to_category_name' => $target->getName(),
                    'to_subcategory_name' => $targetSubcategoryName,
                    'changed' => $changed,
                ];
            }

            return $results;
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
}
