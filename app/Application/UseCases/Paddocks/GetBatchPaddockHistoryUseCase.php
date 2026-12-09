<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Entities\BatchPaddockStayEntity;
use App\Core\Interfaces\IPaddockRepository;

/** The paddocks a batch went through, newest first. */
final class GetBatchPaddockHistoryUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
    ) {
    }

    /** @return list<BatchPaddockStayEntity> */
    public function __invoke(int $batchId, int $companyId): array
    {
        return $this->paddocks->staysOfBatch($batchId, $companyId);
    }
}
