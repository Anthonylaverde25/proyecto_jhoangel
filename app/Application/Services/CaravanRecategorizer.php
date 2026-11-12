<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\AnimalCategoryEntity;
use App\Core\Entities\CaravanEntity;
use App\Core\Enums\CastrationStatus;
use App\Core\Enums\CategoryChangeCause;
use App\Core\Enums\CategoryChangeSource;
use App\Core\Exceptions\DomainException;
use App\Core\Interfaces\IAnimalCategoryRepository;
use App\Core\Interfaces\ICaravanCastrationRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\ICategoryChangeRepository;
use App\Core\Services\CastrationPolicy;

final class CaravanRecategorizer
{
    public function __construct(
        private readonly ICaravanRepository $caravanRepository,
        private readonly IAnimalCategoryRepository $categoryRepository,
        private readonly ICategoryChangeRepository $categoryChangeRepository,
        private readonly ICaravanCastrationRepository $castrationRepository,
        private readonly CastrationPolicy $castrationPolicy = new CastrationPolicy()
    ) {
    }

    /**
     * Moves the caravan to the target category (and subcategory), saves it and records the
     * event. A subcategory of another category is refused (H1); a castrated animal is refused
     * TORITO / TORO (CS9). No-op when nothing changes.
     */
    public function change(
        CaravanEntity $caravan,
        int $toCategoryId,
        ?int $toSubcategoryId,
        CategoryChangeCause $cause,
        string $occurredOn,
        ?CategoryChangeSource $source,
        ?int $sourceId,
        ?int $userId,
        ?string $notes = null
    ): void {
        if ($caravan->getCategoryId() === $toCategoryId && $caravan->getSubcategoryId() === $toSubcategoryId) {
            return;
        }

        [$toCategory, $toSubcategoryName] = $this->target($caravan, $toCategoryId, $toSubcategoryId, $cause);

        $fromCategoryId = $caravan->getCategoryId();
        $fromSubcategoryId = $caravan->getSubcategoryId();

        $caravan->setCategoryId($toCategoryId);
        $caravan->setCategoryCode($toCategory->getCode());
        $caravan->setCategoryName($toCategory->getName());
        $caravan->setSubcategoryId($toSubcategoryId);
        $caravan->setSubcategoryName($toSubcategoryName);

        $this->caravanRepository->save($caravan);

        $this->record($caravan, $fromCategoryId, $fromSubcategoryId, $toCategoryId, $toSubcategoryId, $cause, $occurredOn, $source, $sourceId, $userId, $notes);
    }

    /**
     * The same change and the same event as `change()`, written narrowly: only the category pair
     * of the caravan, never a full `save()`.
     *
     * For flows that already wrote other columns of the caravan in the same transaction (a
     * transfer moves its batch and its dentition first): saving the entity read before them
     * would put those columns back. The entity is only read for what the animal was.
     */
    public function reclassify(
        CaravanEntity $caravan,
        int $toCategoryId,
        ?int $toSubcategoryId,
        CategoryChangeCause $cause,
        string $occurredOn,
        CategoryChangeSource $source,
        ?int $sourceId,
        ?int $userId,
        ?string $notes = null
    ): void {
        if ($caravan->getCategoryId() === $toCategoryId && $caravan->getSubcategoryId() === $toSubcategoryId) {
            return;
        }

        $this->target($caravan, $toCategoryId, $toSubcategoryId, $cause);

        $this->caravanRepository->updateCategory((int) $caravan->getId(), $toCategoryId, $toSubcategoryId);

        $this->record(
            $caravan,
            $caravan->getCategoryId(),
            $caravan->getSubcategoryId(),
            $toCategoryId,
            $toSubcategoryId,
            $cause,
            $occurredOn,
            $source,
            $sourceId,
            $userId,
            $notes
        );
    }

    /**
     * The target category and the name of its subcategory, after the checks every change obeys.
     *
     * @return array{0: AnimalCategoryEntity, 1: ?string}
     *
     * @throws DomainException
     */
    private function target(CaravanEntity $caravan, int $toCategoryId, ?int $toSubcategoryId, CategoryChangeCause $cause): array
    {
        $toCategory = $this->categoryRepository->findById($toCategoryId);
        if ($toCategory === null) {
            throw new DomainException("La categoría destino ID {$toCategoryId} no existe.");
        }

        $status = $caravan->getCastrationStatus();
        if ($cause !== CategoryChangeCause::CORRECTION && !$this->castrationPolicy->allowsCategory($status, $toCategory->getCode())) {
            throw new DomainException("{$caravan->label()} está castrado: no puede pasar a {$toCategory->getName()}.");
        }

        if ($toSubcategoryId === null) {
            return [$toCategory, null];
        }

        foreach ($this->categoryRepository->getSubcategoriesByCategoryId($toCategoryId) as $sub) {
            if ($sub->getId() === $toSubcategoryId) {
                return [$toCategory, $sub->getName()];
            }
        }

        throw new DomainException("La subcategoría ID {$toSubcategoryId} no pertenece a la categoría {$toCategory->getName()}.");
    }

    private function record(
        CaravanEntity $caravan,
        ?int $fromCategoryId,
        ?int $fromSubcategoryId,
        int $toCategoryId,
        ?int $toSubcategoryId,
        CategoryChangeCause $cause,
        string $occurredOn,
        ?CategoryChangeSource $source,
        ?int $sourceId,
        ?int $userId,
        ?string $notes
    ): void {
        $this->categoryChangeRepository->record(
            companyId: $caravan->getCompanyId() ?? 0,
            caravanId: (int) $caravan->getId(),
            fromCategoryId: $fromCategoryId,
            fromSubcategoryId: $fromSubcategoryId,
            toCategoryId: $toCategoryId,
            toSubcategoryId: $toSubcategoryId,
            cause: $cause,
            occurredOn: $occurredOn,
            sourceType: $source,
            sourceId: $sourceId,
            userId: $userId,
            notes: $notes
        );
    }

    /**
     * The guard of the paths that still write the category on their own (DC7).
     *
     * @param array<int, int> $categoryIdByCaravanId caravanId => targetCategoryId
     * @return array<int, string> caravan id => message, for those refused
     */
    public function refusals(array $categoryIdByCaravanId): array
    {
        if ($categoryIdByCaravanId === []) {
            return [];
        }

        // Cache category entities
        $allCategories = $this->categoryRepository->all();
        $categoriesById = [];
        foreach ($allCategories as $cat) {
            if ($cat->getId() !== null) {
                $categoriesById[$cat->getId()] = $cat;
            }
        }

        // Filter those caravans whose target is TORITO or TORO
        $caravansToCheck = [];
        foreach ($categoryIdByCaravanId as $caravanId => $targetCatId) {
            $targetCat = $categoriesById[$targetCatId] ?? null;
            if ($targetCat !== null && in_array(strtoupper($targetCat->getCode()), ['TORITO', 'TORO'], true)) {
                $caravansToCheck[$caravanId] = $targetCat;
            }
        }

        if ($caravansToCheck === []) {
            return [];
        }

        $activeCastrations = $this->castrationRepository->activeByCaravans(array_keys($caravansToCheck));

        $refusals = [];
        foreach ($caravansToCheck as $caravanId => $targetCat) {
            $caravan = $this->caravanRepository->findById($caravanId);
            if ($caravan === null) {
                continue;
            }

            $hasActiveCastration = isset($activeCastrations[$caravanId]);
            $status = $this->castrationPolicy->status(
                $caravan->getSex(),
                $caravan->getCategoryCode(),
                $hasActiveCastration
            );

            if (!$this->castrationPolicy->allowsCategory($status, $targetCat->getCode())) {
                $refusals[$caravanId] = "{$caravan->label()} está castrado: no puede pasar a {$targetCat->getName()}.";
            }
        }

        return $refusals;
    }
}
