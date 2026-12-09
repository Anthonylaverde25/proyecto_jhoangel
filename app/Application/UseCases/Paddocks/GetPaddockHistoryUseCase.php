<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Entities\BatchPaddockStayEntity;
use App\Core\Interfaces\IPaddockRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** The batches a paddock held, newest first. */
final class GetPaddockHistoryUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
    ) {
    }

    /** @return list<BatchPaddockStayEntity> */
    public function __invoke(int $paddockId, int $companyId): array
    {
        $this->paddocks->findById($paddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');

        return $this->paddocks->staysOfPaddock($paddockId, $companyId);
    }
}
