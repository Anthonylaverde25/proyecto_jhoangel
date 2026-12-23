<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Entities\PaddockWaterloggingEntity;
use App\Core\ValueObjects\PaddockWaterloggingTendency;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** One time a paddock was under water. @property-read PaddockWaterloggingEntity $resource */
class PaddockWaterloggingResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $w = $this->resource;

        return [
            'id' => $w->id,
            'paddock_id' => $w->paddockId,
            'extent' => $w->extent->value,
            'extent_label' => $w->extent->label(),
            'started_on' => $w->startedOn,
            // First day without water; null = it still has.
            'ended_on' => $w->endedOn,
            'is_current' => $w->isOpen(),
            // Days it lasted, or it has been so far.
            'days' => $w->days() ?? PaddockDays::since($w->startedOn),
            // null = the whole paddock, or nobody said how much.
            'area_ha' => $w->areaHa,
            'notes' => $w->notes,
        ];
    }

    /** @return array<string, mixed>|null */
    public static function tendency(?PaddockWaterloggingTendency $tendency): ?array
    {
        return $tendency === null ? null : [
            'times' => $tendency->times,
            'first_on' => $tendency->firstOn,
            'average_days' => $tendency->averageDays,
            'has_lowland' => $tendency->hasLowland,
            'lowland_percent' => $tendency->lowlandPercent,
        ];
    }
}
