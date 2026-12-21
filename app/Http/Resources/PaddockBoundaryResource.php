<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Services\PaddockBoundaryWarnings;
use App\Core\ValueObjects\PaddockBoundaryView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A current outline as a GeoJSON Feature. Its location is sensitive (RNF5): it is only served to the
 * map, never to AI clients (RestrictMcpTokenScope).
 *
 * @property-read PaddockBoundaryView $resource
 */
class PaddockBoundaryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $view = $this->resource;
        $boundary = $view->boundary;
        $measures = $boundary->measures;

        return [
            'type' => 'Feature',
            'id' => $boundary->id,
            'geometry' => $boundary->polygon->toGeoJson(),
            'properties' => [
                'paddock_id' => $boundary->paddockId,
                'name' => $view->paddockName,
                'code' => $view->paddockCode,
                'kind' => $view->paddockKind->value,
                'is_active' => $view->paddockActive,
                'declared_area_ha' => $view->declaredAreaHa,
                'measured_area_ha' => $measures->areaHa,
                'area_gap_pct' => PaddockBoundaryWarnings::gapPct($measures->areaHa, $view->declaredAreaHa),
                'centroid' => [$measures->centroidLng, $measures->centroidLat],
                'drawn_at' => $boundary->createdAt?->format(\DateTimeInterface::ATOM),
                'drawn_by' => $view->drawnBy,
            ],
        ];
    }
}
