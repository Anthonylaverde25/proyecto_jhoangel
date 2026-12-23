<?php

declare(strict_types=1);

namespace App\Application\UseCases\Companies;

use App\Core\Catalogs\BaseForageCatalog;
use App\Core\Interfaces\ICompanyForageCatalogRepository;

/**
 * Gives a company its base forages. Idempotent: runs from the company observer and the seeder
 * without duplicating or overwriting.
 */
final class BootstrapCompanyForagesUseCase
{
    public function __construct(
        private readonly ICompanyForageCatalogRepository $repository,
        private readonly BaseForageCatalog $catalog,
    ) {
    }

    public function __invoke(int $companyId): void
    {
        $this->repository->seedBaseForages($companyId, $this->catalog);
    }
}
