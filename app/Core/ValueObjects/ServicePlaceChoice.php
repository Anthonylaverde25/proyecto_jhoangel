<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * Where a natural service happens, as the user chose it (P18): the paddock the served batch is in
 * (the default), another registered paddock, or a place not registered in the system.
 */
final readonly class ServicePlaceChoice
{
    private function __construct(
        public ?int $paddockId,
        public bool $unregistered,
    ) {
    }

    public static function whereTheBatchIs(): self
    {
        return new self(null, false);
    }

    public static function paddock(int $paddockId): self
    {
        return new self($paddockId, false);
    }

    public static function unregistered(): self
    {
        return new self(null, true);
    }

    public static function fromInput(mixed $paddockId, mixed $unregistered): self
    {
        if (filter_var($unregistered, FILTER_VALIDATE_BOOLEAN)) {
            return self::unregistered();
        }

        return $paddockId !== null && $paddockId !== '' ? self::paddock((int) $paddockId) : self::whereTheBatchIs();
    }
}
