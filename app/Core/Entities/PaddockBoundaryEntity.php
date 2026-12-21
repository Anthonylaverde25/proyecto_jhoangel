<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\PaddockBoundarySource;
use App\Core\Exceptions\DomainException;
use App\Core\Services\GeodesicGeometry;
use App\Core\ValueObjects\GeoMeasures;
use App\Core\ValueObjects\GeoPolygon;

/**
 * One version of a paddock's outline (MP1). Immutable: redrawing creates a new version and closes
 * this one; removing the outline closes it without a successor. Its measures are taken once, from
 * its own polygon, so they always describe it.
 */
final readonly class PaddockBoundaryEntity
{
    public function __construct(
        public ?int $id,
        public int $companyId,
        public int $paddockId,
        public GeoPolygon $polygon,
        public GeoMeasures $measures,
        public PaddockBoundarySource $source,
        public ?int $createdByUserId,
        public ?\DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $supersededAt,
    ) {
    }

    public static function draw(int $companyId, int $paddockId, GeoPolygon $polygon, PaddockBoundarySource $source, ?int $userId): self
    {
        return new self(null, $companyId, $paddockId, $polygon, GeodesicGeometry::measure($polygon), $source, $userId, null, null);
    }

    public function isCurrent(): bool
    {
        return $this->supersededAt === null;
    }

    /** The same version, closed: the only change a version ever goes through. */
    public function superseded(\DateTimeImmutable $at): self
    {
        if (!$this->isCurrent()) {
            throw new DomainException('Esta versión del contorno ya fue reemplazada.');
        }

        return new self($this->id, $this->companyId, $this->paddockId, $this->polygon, $this->measures, $this->source, $this->createdByUserId, $this->createdAt, $at);
    }
}
