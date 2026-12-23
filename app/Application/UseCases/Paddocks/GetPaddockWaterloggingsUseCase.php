<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Entities\PaddockWaterloggingEntity;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IPaddockWaterloggingRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** Every time a paddock was under water, newest first. */
final class GetPaddockWaterloggingsUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IPaddockWaterloggingRepository $waterloggings,
    ) {
    }

    /** @return list<PaddockWaterloggingEntity> */
    public function __invoke(int $paddockId, int $companyId): array
    {
        $this->paddocks->findById($paddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');

        return $this->waterloggings->ofPaddock($paddockId, $companyId);
    }
}
