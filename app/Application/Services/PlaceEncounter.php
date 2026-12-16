<?php

declare(strict_types=1);

namespace App\Application\Services;

/**
 * A move that puts batches and bulls together for the first time: which batches come to the paddock
 * with it, and which ones the user has to answer for.
 */
final readonly class PlaceEncounter
{
    /**
     * @param list<int> $arrivingBatchIds not in the paddock yet
     * @param list<int> $newcomerBatchIds the only ones asked about (arriving, or already there when the bulls come)
     */
    public function __construct(
        public array $arrivingBatchIds,
        public array $newcomerBatchIds,
        public string $orderCode,
    ) {
    }
}
