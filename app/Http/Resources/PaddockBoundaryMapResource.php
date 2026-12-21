<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Application\DTOs\PaddockBoundaryMap;
use App\Core\ValueObjects\PaddockBoundaryView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The company's outlines as a GeoJSON FeatureCollection, with the box that frames them (null when
 * nothing is drawn yet: the map opens on the reference field).
 *
 * @property-read PaddockBoundaryMap $resource
 */
class PaddockBoundaryMapResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'type' => 'FeatureCollection',
            'bbox' => $this->resource->bbox,
            'features' => array_map(
                fn (PaddockBoundaryView $view) => (new PaddockBoundaryResource($view))->toArray($request),
                $this->resource->views,
            ),
        ];
    }
}
