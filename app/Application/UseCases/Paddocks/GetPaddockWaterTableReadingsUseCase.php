<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Entities\PaddockWaterTableReadingEntity;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IPaddockWaterTableRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** Every reading of the water table of a paddock, newest first. */
final class GetPaddockWaterTableReadingsUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IPaddockWaterTableRepository $readings,
    ) {
    }

    /** @return list<PaddockWaterTableReadingEntity> */
    public function __invoke(int $paddockId, int $companyId): array
    {
        $this->paddocks->findById($paddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');

        return $this->readings->ofPaddock($paddockId, $companyId);
    }
}
