<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\ValueObjects\Place\PlaceAnimal;
use App\Core\ValueObjects\Place\PlaceBatch;

/**
 * Which heifers of a batch chosen for a service have another destination, so the user says what
 * they are for now: the ones of a commercial heifer batch, the ones classified for slaughter in
 * any batch, and the ones of any other Recría batch with no destination on record. A replacement
 * heifer already has hers, and one of a Cría batch is there to breed.
 */
final class HeiferDestinationPolicy
{
    public const HEIFER = 'VAQUILLONA';
    public const REPLACEMENT = 'REPOSICION';
    /** The batch type of the replacement heifers. */
    public const REPLACEMENT_TYPE = 'GROWING_REPLACEMENT_FEMALES';

    private const COMMERCIAL_TYPE = 'GROWING_HEIFERS';
    private const GROWING = 'RECRIA';

    public function __construct(private readonly PaddockOccupancyPolicy $occupancy)
    {
    }

    /**
     * Empty heifers of the batch that the bulls are for (the unfit ones have their own question).
     *
     * @param list<int> $exceptIds females that leave the batch before the service
     * @param list<int>|null $onlyIds the females picked one by one; null = the whole batch
     * @return list<PlaceAnimal>
     */
    public function heifers(PlaceBatch $batch, array $exceptIds = [], ?array $onlyIds = null): array
    {
        $fit = array_diff(
            array_column($this->occupancy->exposableFemales($batch), 'id'),
            array_column($this->occupancy->unfitFemales($batch), 'id'),
            $exceptIds
        );

        return array_values(array_filter(
            $batch->animals,
            static fn (PlaceAnimal $a): bool => $a->categoryCode === self::HEIFER
                && in_array($a->id, $fit, true)
                && ($onlyIds === null || in_array($a->id, $onlyIds, true))
        ));
    }

    /**
     * @param list<PlaceAnimal> $heifers
     * @return list<PlaceAnimal> the ones the user is asked about
     */
    public function asked(PlaceBatch $batch, array $heifers): array
    {
        return array_values(array_filter(
            $heifers,
            static fn (PlaceAnimal $a): bool => $a->subcategoryCode !== self::REPLACEMENT
                && ($a->subcategoryCode !== null || $batch->batchTypeCode === self::COMMERCIAL_TYPE || $batch->activityCode === self::GROWING)
        ));
    }

    /**
     * Whether what is on record for all of them is fattening or sale, and not simply nothing.
     *
     * @param list<PlaceAnimal> $asked
     */
    public function hadAnotherDestination(PlaceBatch $batch, array $asked): bool
    {
        return $batch->batchTypeCode === self::COMMERCIAL_TYPE
            || array_filter($asked, static fn (PlaceAnimal $a): bool => $a->subcategoryCode === null) === [];
    }
}
