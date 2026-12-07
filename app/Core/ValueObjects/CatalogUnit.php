<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/** A unit of measure of the company, as the line unit resolution needs it (Delivery I). */
final readonly class CatalogUnit
{
    public function __construct(
        public int $id,
        public string $code,
        public string $dimension,
        /** Decimal text; null when the unit converts to no other (DOSE, SERVICE). */
        public ?string $factorToBase,
    ) {
    }

    public function convertsWith(self $other): bool
    {
        return $this->dimension === $other->dimension && $this->factorToBase !== null && $other->factorToBase !== null;
    }
}
