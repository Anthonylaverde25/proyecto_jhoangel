<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\ValueObjects\Place\PlaceAnimal;

/**
 * Reads the animals standing in the place of a service, as the occupancy rules see them.
 */
interface IServicePlaceReader
{
    /**
     * The animals in possession of each batch on the day.
     *
     * @param list<int> $batchIds
     * @return array<int, list<PlaceAnimal>> keyed by batch id
     */
    public function animalsOf(array $batchIds, int $companyId): array;

    /** The paddock a planned order was meant for (P8), null when it named none. */
    public function plannedPaddockOf(int $serviceOrderId, int $companyId): ?int;
}
