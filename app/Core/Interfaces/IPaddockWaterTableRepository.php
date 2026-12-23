<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\PaddockWaterTableReadingEntity;

/** The readings of the water table of each paddock. Every query filters by company explicitly. */
interface IPaddockWaterTableRepository
{
    /** Newest first. @return list<PaddockWaterTableReadingEntity> */
    public function ofPaddock(int $paddockId, int $companyId): array;

    /**
     * The last reading of each paddock and the one before it, if any; a paddock never measured is left out.
     *
     * @return array<int, list<PaddockWaterTableReadingEntity>> by paddock id, newest first
     */
    public function lastTwoByPaddock(int $companyId): array;

    /** Creates it, or corrects the one with its id keeping who recorded it first. */
    public function save(PaddockWaterTableReadingEntity $reading): PaddockWaterTableReadingEntity;

    public function delete(int $readingId, int $companyId): void;
}
