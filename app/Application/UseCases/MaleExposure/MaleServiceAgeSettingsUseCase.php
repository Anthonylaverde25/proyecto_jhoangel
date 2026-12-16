<?php

declare(strict_types=1);

namespace App\Application\UseCases\MaleExposure;

use App\Core\Interfaces\IMaleServiceAgeRepository;
use App\Core\ValueObjects\MaleServiceAge;

/** The company's age of service for males that are not castrated: Configuración → Hacienda. */
final class MaleServiceAgeSettingsUseCase
{
    public function __construct(private readonly IMaleServiceAgeRepository $ages)
    {
    }

    /** @return array{service_age_months: int, warning_months: int} */
    public function __invoke(int $companyId, ?MaleServiceAge $age = null): array
    {
        if ($age !== null) {
            $this->ages->save($companyId, $age);
        }
        $current = $this->ages->forCompany($companyId);

        return ['service_age_months' => $current->months, 'warning_months' => $current->warningMonths];
    }
}
