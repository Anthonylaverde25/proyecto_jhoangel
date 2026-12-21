<?php

declare(strict_types=1);

namespace App\Application\DTOs;

use App\Core\ValueObjects\PaddockBoundaryView;

/** Every current outline of the company and the box that frames them all on the map. */
final readonly class PaddockBoundaryMap
{
    /**
     * @param list<PaddockBoundaryView> $views
     * @param array{0: float, 1: float, 2: float, 3: float}|null $bbox [minLng, minLat, maxLng, maxLat]; null without outlines
     */
    public function __construct(
        public array $views,
        public ?array $bbox,
    ) {
    }
}
