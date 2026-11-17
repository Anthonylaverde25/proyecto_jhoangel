<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Application\DTOs\Caravans\CaravanDatasheetDTO;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Serializes the consolidated technical datasheet of a caravan.
 *
 * @property-read CaravanDatasheetDTO $resource
 */
class CaravanDatasheetResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'generated_at' => $this->resource->generatedAt,
            'company' => $this->resource->company,
            'permissions' => $this->resource->permissions,
            'animal' => $this->resource->animal,
            'weights' => $this->resource->weights,
            'reproduction' => $this->resource->reproduction,
            'health' => $this->resource->health,
            'lineage' => $this->resource->lineage,
            'traceability' => $this->resource->traceability,
        ];
    }
}
