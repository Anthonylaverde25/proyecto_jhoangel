<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\ValueObjects\PaddockEnvironmentArea;

/** The kinds of land of each paddock. Every query filters by company explicitly. */
interface IPaddockEnvironmentRepository
{
    /** Highest land first; a paddock nobody described is left out. @return array<int, list<PaddockEnvironmentArea>> by paddock id */
    public function byPaddock(int $companyId): array;

    /**
     * Leaves the paddock with exactly these.
     *
     * @param list<PaddockEnvironmentArea> $environments
     */
    public function replace(int $paddockId, int $companyId, array $environments, ?int $userId): void;
}
