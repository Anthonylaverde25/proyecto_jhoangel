<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use InvalidArgumentException;

/**
 * A candidate or confirmed sire attached to a gestation: either a physical caravan bull or an
 * external semen catalog sire (never both).
 */
final class SireEntry
{
    public function __construct(
        private readonly ?int $sireId,
        private readonly string $sireIdentification,
        private readonly bool $isConfirmed = false,
        private readonly ?int $semenSireId = null
    ) {
        if (($this->sireId === null) === ($this->semenSireId === null)) {
            throw new InvalidArgumentException('A sire entry must reference either a caravan bull or a semen sire, not both.');
        }
    }

    public function getSireId(): ?int
    {
        return $this->sireId;
    }

    public function getSemenSireId(): ?int
    {
        return $this->semenSireId;
    }

    public function isSemenSire(): bool
    {
        return $this->semenSireId !== null;
    }

    public function getSireIdentification(): string
    {
        return $this->sireIdentification;
    }

    public function isConfirmed(): bool
    {
        return $this->isConfirmed;
    }

    public function key(): string
    {
        return $this->sireId !== null ? "caravan:{$this->sireId}" : "sire:{$this->semenSireId}";
    }
}
