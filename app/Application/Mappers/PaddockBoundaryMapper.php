<?php

declare(strict_types=1);

namespace App\Application\Mappers;

use App\Core\Entities\PaddockBoundaryEntity;
use App\Core\Enums\PaddockBoundarySource;
use App\Core\Enums\PaddockKind;
use App\Core\ValueObjects\GeoMeasures;
use App\Core\ValueObjects\GeoPolygon;
use App\Core\ValueObjects\PaddockBoundaryView;
use App\Models\PaddockBoundary;

final class PaddockBoundaryMapper
{
    public static function toEntity(PaddockBoundary $model): PaddockBoundaryEntity
    {
        return new PaddockBoundaryEntity(
            id: (int) $model->id,
            companyId: (int) $model->company_id,
            paddockId: (int) $model->paddock_id,
            // Stored already normalized: reading it through the value object gives back the same ring.
            polygon: GeoPolygon::fromGeoJson($model->geometry),
            measures: new GeoMeasures(
                areaHa: number_format((float) $model->area_ha, 4, '.', ''),
                centroidLng: (float) $model->centroid_lng,
                centroidLat: (float) $model->centroid_lat,
                minLng: (float) $model->min_lng,
                minLat: (float) $model->min_lat,
                maxLng: (float) $model->max_lng,
                maxLat: (float) $model->max_lat,
            ),
            source: PaddockBoundarySource::from((string) $model->source),
            createdByUserId: $model->created_by_user_id !== null ? (int) $model->created_by_user_id : null,
            createdAt: $model->created_at,
            supersededAt: $model->superseded_at,
        );
    }

    /** @return array<string, mixed> the columns of a new version */
    public static function toAttributes(PaddockBoundaryEntity $boundary): array
    {
        $m = $boundary->measures;

        return [
            'company_id' => $boundary->companyId,
            'paddock_id' => $boundary->paddockId,
            'current_paddock_id' => $boundary->isCurrent() ? $boundary->paddockId : null,
            'geometry' => $boundary->polygon->toGeoJson(),
            'area_ha' => $m->areaHa,
            'centroid_lng' => $m->centroidLng,
            'centroid_lat' => $m->centroidLat,
            'min_lng' => $m->minLng,
            'min_lat' => $m->minLat,
            'max_lng' => $m->maxLng,
            'max_lat' => $m->maxLat,
            'source' => $boundary->source->value,
            'created_by_user_id' => $boundary->createdByUserId,
            'superseded_at' => $boundary->supersededAt,
        ];
    }

    /** A version with its paddock and author loaded. */
    public static function toView(PaddockBoundary $model): PaddockBoundaryView
    {
        $paddock = $model->paddock;

        return new PaddockBoundaryView(
            boundary: self::toEntity($model),
            paddockName: (string) $paddock->name,
            paddockCode: $paddock->code !== null ? (string) $paddock->code : null,
            paddockKind: PaddockKind::from((string) $paddock->kind),
            paddockActive: (bool) $paddock->is_active,
            declaredAreaHa: $paddock->area_ha !== null ? number_format((float) $paddock->area_ha, 2, '.', '') : null,
            drawnBy: $model->author?->name !== null ? (string) $model->author->name : null,
        );
    }
}
