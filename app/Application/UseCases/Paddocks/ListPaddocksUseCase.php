<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Entities\PaddockEntity;
use App\Core\Interfaces\IPaddockRepository;

/** The company's paddocks, active first; for selectors and the settings grid. */
final class ListPaddocksUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
    ) {
    }

    /** @return list<PaddockEntity> */
    public function __invoke(int $companyId, bool $onlyActive = false): array
    {
        return $this->paddocks->findAll($companyId, $onlyActive);
    }
}
