<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\PaddockWaterloggingEntity;

/** The times each paddock was under water. Every query filters by company explicitly. */
interface IPaddockWaterloggingRepository
{
    /** Newest first. @return list<PaddockWaterloggingEntity> */
    public function ofPaddock(int $paddockId, int $companyId): array;

    /** Newest first; a paddock never recorded is left out. @return array<int, list<PaddockWaterloggingEntity>> by paddock id */
    public function byPaddock(int $companyId): array;

    /** Creates it, or corrects the one with its id keeping who recorded it first. */
    public function save(PaddockWaterloggingEntity $waterlogging): PaddockWaterloggingEntity;

    public function delete(int $waterloggingId, int $companyId): void;
}
