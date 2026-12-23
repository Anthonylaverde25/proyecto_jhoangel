<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Entities\PaddockWaterTableSalinityEntity;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IPaddockWaterTableSalinityRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** Every salinity sample of the water table of a paddock, newest first. */
final class GetPaddockWaterTableSalinitiesUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IPaddockWaterTableSalinityRepository $samples,
    ) {
    }

    /** @return list<PaddockWaterTableSalinityEntity> */
    public function __invoke(int $paddockId, int $companyId): array
    {
        $this->paddocks->findById($paddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');

        return $this->samples->ofPaddock($paddockId, $companyId);
    }
}
