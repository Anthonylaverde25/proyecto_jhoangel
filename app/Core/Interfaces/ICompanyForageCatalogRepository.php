<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Catalogs\BaseForageCatalog;

interface ICompanyForageCatalogRepository
{
    /** Inserts only the forages the company lacks, by code or name; never touches what it edited. */
    public function seedBaseForages(int $companyId, BaseForageCatalog $catalog): void;
}
