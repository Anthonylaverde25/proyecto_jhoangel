<?php

declare(strict_types=1);

namespace App\Core\ValueObjects\Place;

use App\Core\ValueObjects\MaleServiceAge;

/**
 * A batch in the place of a service: one of the batches to serve or another one standing there.
 *
 * $breedingBatch: own and of the Cría activity, so its empty females are the ones a service is for.
 * $canBeServed: it could be served by this order today (Cría, own and without an unclosed order).
 * $maleServiceAgeMonths: from what age the company takes an entire male as able to serve.
 */
final readonly class PlaceBatch
{
    /**
     * @param list<PlaceAnimal> $animals
     */
    public function __construct(
        public int $id,
        public string $name,
        public bool $served,
        public bool $quarantine,
        public bool $breedingBatch,
        public bool $canBeServed,
        public ?string $activityName,
        public array $animals,
        public int $maleServiceAgeMonths = MaleServiceAge::DEFAULT_MONTHS,
    ) {
    }
}
