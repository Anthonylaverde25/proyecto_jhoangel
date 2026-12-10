<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\PaddockStaySource;

/**
 * Where the bulls of a natural service are, between two dates (P18): once per order, not per bull.
 * paddockId null = a place not registered in the system; leftOn null = the current place.
 */
final readonly class ServiceOrderLocationEntity
{
    public function __construct(
        public int $id,
        public int $companyId,
        public int $serviceOrderId,
        public ?int $paddockId,
        public string $enteredOn,
        public ?string $leftOn,
        public PaddockStaySource $source,
        public ?int $movedByUserId,
        public ?string $paddockName = null,
        public ?string $movedByName = null,
    ) {
    }

    public function isCurrent(): bool
    {
        return $this->leftOn === null;
    }

    public function placeLabel(): string
    {
        return $this->paddockId === null ? 'Lugar sin registrar' : ($this->paddockName ?? 'Potrero');
    }
}
