<?php

declare(strict_types=1);

namespace App\Application\UseCases\CategoryChanges;

use App\Application\Services\CategoryChangeGuard;
use App\Core\Enums\CategoryChangeCause;
use App\Core\Exceptions\ChangeCaravanCategoryException;
use App\Core\Interfaces\IAnimalCategoryRepository;
use App\Core\Interfaces\ICaravanCastrationRepository;
use App\Core\Interfaces\ICaravanRepository;

/**
 * The categories one caravan may take by hand today, each with the cause that allows it: as the
 * owner's decision, only as a load correction, or not at all (with the reason). Categories of the
 * other sex are left out. Read by the change dialog and by AI clients before proposing a change.
 */
final class ListCaravanCategoryOptionsUseCase
{
    public function __construct(
        private readonly ICaravanRepository $caravanRepository,
        private readonly IAnimalCategoryRepository $categoryRepository,
        private readonly ICaravanCastrationRepository $castrationRepository,
        private readonly CategoryChangeGuard $guard
    ) {
    }

    /**
     * @return array{
     *     caravan_id: int,
     *     identification: string,
     *     sex: string,
     *     category_id: ?int,
     *     category_name: ?string,
     *     subcategory_id: ?int,
     *     subcategory_name: ?string,
     *     castration_status: ?string,
     *     blocked_reason: ?string,
     *     options: list<array{
     *         category_id: int,
     *         code: string,
     *         name: string,
     *         subcategories: list<array{id: int, name: string}>,
     *         is_current: bool,
     *         allowed_as: list<string>,
     *         requires_correction: bool,
     *         reason: ?string
     *     }>
     * }
     */
    public function __invoke(int $companyId, int $caravanId, ?string $occurredOn = null): array
    {
        $caravan = $this->caravanRepository->findById($caravanId);
        if ($caravan === null || $caravan->getCompanyId() !== $companyId) {
            throw ChangeCaravanCategoryException::on('caravan_id', 'La caravana no existe o no pertenece a la empresa.');
        }

        $date = $occurredOn ?? date('Y-m-d');
        $serviceOrderCode = $this->castrationRepository->activeServiceBulls([$caravanId])[$caravanId] ?? null;
        $sex = $caravan->getSex()->value;

        $options = [];
        foreach ($this->categoryRepository->all() as $category) {
            if ($category->getSex() !== 'BOTH' && $category->getSex() !== $sex) {
                continue;
            }

            $asDecision = $this->guard->refusal($caravan, $category, CategoryChangeCause::MANAGEMENT_DECISION, $date, $serviceOrderCode);
            $asCorrection = $this->guard->refusal($caravan, $category, CategoryChangeCause::CORRECTION, $date, $serviceOrderCode);

            $allowedAs = [];
            if ($asDecision === null) {
                $allowedAs[] = CategoryChangeCause::MANAGEMENT_DECISION->value;
            }
            if ($asCorrection === null) {
                $allowedAs[] = CategoryChangeCause::CORRECTION->value;
            }

            $options[] = [
                'category_id' => (int) $category->getId(),
                'code' => $category->getCode(),
                'name' => $category->getName(),
                'subcategories' => array_map(
                    static fn ($sub) => ['id' => (int) $sub->getId(), 'name' => $sub->getName()],
                    $this->categoryRepository->getSubcategoriesByCategoryId((int) $category->getId())
                ),
                'is_current' => $caravan->getCategoryId() === $category->getId(),
                'allowed_as' => $allowedAs,
                'requires_correction' => $asDecision !== null && $asCorrection === null,
                // What stops the decision: the reason a correction is needed, or why neither works.
                'reason' => $asDecision,
            ];
        }

        return [
            'caravan_id' => $caravanId,
            'identification' => $caravan->label(),
            'sex' => $sex,
            'category_id' => $caravan->getCategoryId(),
            'category_name' => $caravan->getCategoryName(),
            'subcategory_id' => $caravan->getSubcategoryId(),
            'subcategory_name' => $caravan->getSubcategoryName(),
            'castration_status' => $caravan->getCastrationStatus()?->value,
            'blocked_reason' => $this->guard->blocked($caravan),
            'options' => $options,
        ];
    }
}
