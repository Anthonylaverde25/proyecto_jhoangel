<?php

declare(strict_types=1);

namespace App\Core\ValueObjects\Place;

/**
 * What stands, on the start day, in the place where the bulls of a service go out: a paddock or,
 * with no paddock, the own space of the served batches (P3).
 */
final readonly class PlaceSnapshot
{
    /**
     * @param list<PlaceBatch> $batches the served batches first, then the others in the paddock
     * @param list<int> $bullIds the order's bulls: never a conflict of their own place
     */
    public function __construct(
        public ?int $paddockId,
        public ?string $paddockName,
        public ?string $otherOrderCode,
        public string $date,
        public array $batches,
        public array $bullIds,
    ) {
    }

    public function placeName(): string
    {
        return $this->paddockName ?? 'el espacio propio del lote';
    }
}
