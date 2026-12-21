<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\CaravanWeightEntity;
use App\Core\ValueObjects\WeightsAroundDay;

interface ICaravanWeightRepository
{
    public function save(CaravanWeightEntity $weight): CaravanWeightEntity;

    public function findCurrentByCaravanId(int $caravanId): ?CaravanWeightEntity;

    /**
     * @param int $caravanId
     * @return CaravanWeightEntity[]
     */
    public function findByCaravanId(int $caravanId): array;

    /**
     * What the history of each animal says around a day, in one read.
     *
     * @param list<int> $caravanIds
     * @return array<int, WeightsAroundDay> by caravan id; an animal never weighed is absent
     */
    public function aroundDay(array $caravanIds, string $date): array;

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
