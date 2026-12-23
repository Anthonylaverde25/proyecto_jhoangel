<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Entities\ForageEntity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property-read ForageEntity $resource */
class ForageResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $f = $this->resource;

        return [
            'id' => $f->id,
            'code' => $f->code,
            'name' => $f->name,
            'scientific_name' => $f->scientificName,
            'family' => $f->family->value,
            'family_label' => $f->family->label(),
            'life_cycle' => $f->lifeCycle->value,
            'life_cycle_label' => $f->lifeCycle->label(),
            'is_active' => $f->isActive,
        ];
    }
}
