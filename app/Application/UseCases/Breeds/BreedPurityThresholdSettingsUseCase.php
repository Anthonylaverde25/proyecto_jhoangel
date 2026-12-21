<?php

declare(strict_types=1);

namespace App\Application\UseCases\Breeds;

use App\Core\Interfaces\IBreedPurityThresholdRepository;
use App\Core\ValueObjects\BreedComposition;
use App\Core\ValueObjects\BreedPurityThreshold;

/**
 * The company's breed purity threshold: Configuración → Hacienda → Razas (D13). Saving it only
 * applies to new calculations; what is already registered keeps its breed (D14).
 */
final class BreedPurityThresholdSettingsUseCase
{
    public function __construct(private readonly IBreedPurityThresholdRepository $thresholds)
    {
    }

    /**
     * @return array{share: int, percent: float, fraction: string, options: list<array{share: int, percent: float, fraction: string, is_default: bool}>}
     */
    public function __invoke(int $companyId, ?BreedPurityThreshold $threshold = null): array
    {
        if ($threshold !== null) {
            $this->thresholds->save($companyId, $threshold);
        }
        $current = $this->thresholds->forCompany($companyId);

        return [
            'share' => $current->share,
            'percent' => $current->percent(),
            'fraction' => BreedComposition::fraction($current->share),
            'options' => array_map(static fn (int $share): array => [
                'share' => $share,
                'percent' => BreedComposition::percent($share),
                'fraction' => BreedComposition::fraction($share),
                'is_default' => $share === BreedPurityThreshold::DEFAULT,
            ], BreedPurityThreshold::ALLOWED),
        ];
    }
}
