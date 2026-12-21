<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * What a drawn outline measures: geodesic hectares, its centroid and its bounding box, all in
 * WGS84 degrees. Stored with each outline version, which never changes, so they cannot drift.
 */
final readonly class GeoMeasures
{
    public function __construct(
        /** Hectares with 4 decimals: a 400 m² pen is 0.0400. */
        public string $areaHa,
        public float $centroidLng,
        public float $centroidLat,
        public float $minLng,
        public float $minLat,
        public float $maxLng,
        public float $maxLat,
    ) {
    }

    /** @return array{0: float, 1: float, 2: float, 3: float} [minLng, minLat, maxLng, maxLat], as GeoJSON bbox */
    public function bbox(): array
    {
        return [$this->minLng, $this->minLat, $this->maxLng, $this->maxLat];
    }
}
