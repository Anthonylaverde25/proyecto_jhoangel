<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\ValueObjects\PaddockEnvironmentArea;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A kind of land of a paddock. @property-read PaddockEnvironmentArea $resource */
class PaddockEnvironmentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'environment' => $this->resource->environment->value,
            'label' => $this->resource->environment->label(),
            // null = it is there, nobody said how much.
            'area_ha' => $this->resource->areaHa,
        ];
    }

    /**
     * @param list<PaddockEnvironmentArea> $environments
     * @return list<array<string, mixed>>
     */
    public static function rows(array $environments, Request $request): array
    {
        return array_map(static fn (PaddockEnvironmentArea $e): array => (new self($e))->toArray($request), $environments);
    }
}
