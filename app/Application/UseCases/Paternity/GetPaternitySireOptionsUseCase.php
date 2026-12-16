<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paternity;

use App\Core\Interfaces\IMaleServiceAgeRepository;
use App\Core\Interfaces\IPaternityRepository;
use App\Core\Services\SireEligibility;

/**
 * The males that can be picked as the sire of a calf besides its service candidates, each with the
 * span in which he could sire (fertile_from / fertile_until): the screen offers him only for the
 * calves conceived inside it. One not yet of service age, or a steer never registered as castrated, is
 * not offered.
 */
final class GetPaternitySireOptionsUseCase
{
    public function __construct(
        private readonly IPaternityRepository $repository,
        private readonly SireEligibility $eligibility,
        private readonly IMaleServiceAgeRepository $serviceAges
    ) {
    }

    /**
     * @return list<array{id: int, identification: string, category_name: ?string, castrated_on: ?string, fertile_from: ?string, fertile_until: ?string}>
     */
    public function __invoke(int $companyId): array
    {
        $options = [];
        $today = date('Y-m-d');
        $serviceAge = $this->serviceAges->forCompany($companyId)->monthsForPaternity();
        foreach ($this->repository->findSireOptions($companyId) as $male) {
            $period = $this->eligibility->fertilePeriod($male, $serviceAge);
            if ($period === null || ($period['from'] !== null && $period['from'] > $today)) {
                continue;
            }
            $options[] = [
                'id' => $male->id,
                'identification' => $male->identification,
                'category_name' => $male->categoryName,
                'castrated_on' => $male->castratedOn,
                'fertile_from' => $period['from'],
                'fertile_until' => $period['until'],
            ];
        }

        return $options;
    }
}
