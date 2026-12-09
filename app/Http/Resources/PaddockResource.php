<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Entities\PaddockEntity;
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
            'kind' => $p->kind->value,
            'kind_label' => $p->kind->label(),
            'is_active' => $p->isActive,
            'notes' => $p->notes,
        ];
    }
}
