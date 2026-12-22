<?php

declare(strict_types=1);

namespace App\Core\ValueObjects\Place;

use App\Core\ValueObjects\MaleServiceAge;

/**
 * A batch in the place of a service: one of the batches to serve or another one standing there.
 *
 * $breedingBatch: own and of Cría or Recría, so its empty females are the ones a service is for.
 * $canBeServed: it could be served by this order today (Cría or Recría, own and without an unclosed
 * order); $cannotBeServedBecause says why not.
 * $included: the user already said it enters the service; $arriving: it comes to the place with a move.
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
        public bool $included = false,
        public bool $arriving = false,
        public ?string $cannotBeServedBecause = null,
        public ?string $activityCode = null,
        public ?int $batchTypeId = null,
        public ?string $batchTypeCode = null,
    ) {
    }

    /** @param list<PlaceAnimal> $animals */
    public function withAnimals(array $animals): self
    {
        return new self(...['animals' => $animals] + get_object_vars($this));
    }

    /** No animals yet, and of an activity that holds the females a service is for. */
    public function waitsForFemales(): bool
    {
        return $this->animals === [] && $this->breedingBatch;
    }
}
