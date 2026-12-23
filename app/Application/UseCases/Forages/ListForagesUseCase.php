<?php

declare(strict_types=1);

namespace App\Application\UseCases\Forages;

use App\Core\Entities\ForageEntity;
use App\Core\Interfaces\IForageRepository;

/** The company's forages; `$onlyActive` for selectors. */
final class ListForagesUseCase
{
    public function __construct(
        private readonly IForageRepository $forages,
    ) {
    }

    /** @return list<ForageEntity> */
    public function __invoke(int $companyId, bool $onlyActive = false): array
    {
        return $this->forages->findAll($companyId, $onlyActive);
    }
}
