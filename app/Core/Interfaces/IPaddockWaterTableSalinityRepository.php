<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\PaddockWaterTableSalinityEntity;

/** The salinity samples of the water table of each paddock. Every query filters by company explicitly. */
interface IPaddockWaterTableSalinityRepository
{
    /** Newest first. @return list<PaddockWaterTableSalinityEntity> */
    public function ofPaddock(int $paddockId, int $companyId): array;

    /**
     * The last sample of each paddock; one never sampled is left out.
     *
     * @return array<int, PaddockWaterTableSalinityEntity> by paddock id
     */
    public function lastByPaddock(int $companyId): array;

    /** Creates it, or corrects the one with its id keeping who recorded it first. */
    public function save(PaddockWaterTableSalinityEntity $sample): PaddockWaterTableSalinityEntity;

    public function delete(int $sampleId, int $companyId): void;
}
