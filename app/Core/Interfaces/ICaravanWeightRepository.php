<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\CaravanWeightEntity;

interface ICaravanWeightRepository
{
    public function save(CaravanWeightEntity $weight): CaravanWeightEntity;

    public function findCurrentByCaravanId(int $caravanId): ?CaravanWeightEntity;

    /**
     * @param int $caravanId
     * @return CaravanWeightEntity[]
     */
    public function findByCaravanId(int $caravanId): array;

    public function markAllNonCurrentForCaravan(int $caravanId): void;

    /**
     * Whether the animal already has a weighing dated after this day: a weighing loaded late
     * then belongs to the history and must not displace the current one.
     */
    public function hasWeighingAfter(int $caravanId, \DateTimeInterface $date): bool;

    /**
     * A calf weaned without being weighed stops carrying its birth weight as its current one: a
     * weaned calf of 35 kg does not exist, and averaged in its weaning batch it would only count
     * the calves nobody weighed. The birth weight stays in the history.
     */
    public function retireBirthWeightAsCurrent(int $caravanId): void;
}
