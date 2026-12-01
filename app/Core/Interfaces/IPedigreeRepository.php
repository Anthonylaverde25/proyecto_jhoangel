<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\ValueObjects\Genetics\PedigreeGraph;

/**
 * Loads the complete company-scoped pedigree graph for genetic calculations.
 */
interface IPedigreeRepository
{
    public function graphForCompany(int $companyId): PedigreeGraph;

    public function flushCache(?int $companyId = null): void;
}
