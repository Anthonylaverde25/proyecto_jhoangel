<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

/**
 * When each female last calved: the close of her last gestation that ended in a calving, a live
 * calf (also one that died at foot) or a calf born dead. Abortions are not calvings.
 */
interface ICalvingHistory
{
    /**
     * @param int[] $caravanIds
     * @return array<int, array{identification: string, last_calving: string}> Only females that calved.
     */
    public function lastCalvings(array $caravanIds): array;

    /**
     * The last calving of each female on or before a day, leaving out the gestations of one service
     * order: the calving she had before that service, never one the service itself produced.
     *
     * @param int[] $caravanIds
     * @return array<int, array{identification: string, last_calving: string}> Only females that calved.
     */
    public function calvingsBefore(array $caravanIds, string $onOrBefore, int $exceptServiceOrderId): array;
}
