<?php

declare(strict_types=1);

namespace App\Infrastructure\Observers;

use App\Application\UseCases\Companies\BootstrapCompanyForagesUseCase;
use App\Models\Company;

/**
 * Every company is born with its base forages. Seeders run without model events, so ForageSeeder
 * covers them separately.
 */
class CompanyForageCatalogObserver
{
    public function __construct(
        private readonly BootstrapCompanyForagesUseCase $bootstrap
    ) {
    }

    public function created(Company $company): void
    {
        ($this->bootstrap)((int) $company->id);
    }
}
