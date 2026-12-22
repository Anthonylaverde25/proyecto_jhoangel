<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Entities\PaddockEntity;
use App\Core\Services\PaddockBoundaryWarnings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property-read PaddockEntity $resource */
class PaddockResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $p = $this->resource;

        return [
            'id' => $p->id,
            'name' => $p->name,
            'code' => $p->code,
            'area_ha' => $p->areaHa,
            // Declared by the producer; null = not declared and the effective one is the default. Both null for a pen.
            'rest_target_days' => $p->restTargetDays,
            'effective_rest_target_days' => $p->effectiveRestTargetDays(),
            'kind' => $p->kind->value,
            'kind_label' => $p->kind->label(),
            'is_active' => $p->isActive,
            'notes' => $p->notes,
            // Hectares of the drawn outline; area_ha (declared) is the one indicators use (MP4).
            'measured_area_ha' => $p->measuredAreaHa,
            // (measured - declared) / declared in %; null without an outline or without declared hectares.
            'area_gap_pct' => $p->measuredAreaHa === null ? null : PaddockBoundaryWarnings::gapPct($p->measuredAreaHa, $p->areaHa),
        ];
    }
}
