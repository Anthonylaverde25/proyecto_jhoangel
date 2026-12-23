<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Entities\PaddockCoverEntity;
use App\Core\Interfaces\IPaddockCoverRepository;
use App\Core\Interfaces\IPaddockRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** What a paddock was used for over time, newest first. */
final class GetPaddockCoversUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IPaddockCoverRepository $covers,
    ) {
    }

    /** @return list<PaddockCoverEntity> */
    public function __invoke(int $paddockId, int $companyId): array
    {
        $this->paddocks->findById($paddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');

        return $this->covers->ofPaddock($paddockId, $companyId);
    }
}
