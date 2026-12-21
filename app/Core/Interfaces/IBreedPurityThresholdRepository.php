<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\ValueObjects\BreedPurityThreshold;

interface IBreedPurityThresholdRepository
{
    public function forCompany(int $companyId): BreedPurityThreshold;

    public function save(int $companyId, BreedPurityThreshold $threshold): void;
}
