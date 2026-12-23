<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Entities\PaddockCoverEntity;
use App\Core\ValueObjects\CoverForage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** What a paddock is or was used for. @property-read PaddockCoverEntity $resource */
class PaddockCoverResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $c = $this->resource;

        return [
            'id' => $c->id,
            'paddock_id' => $c->paddockId,
            'land_use' => $c->landUse->value,
            'land_use_label' => $c->landUse->label(),
            // null = the producer does not know since when.
            'started_on' => $c->startedOn,
            'ended_on' => $c->endedOn,
            'is_current' => $c->isOpen(),
            // Perennial as soon as one of its plants is; null without plants.
            'life_cycle' => $c->lifeCycle()?->value,
            'life_cycle_label' => $c->lifeCycle()?->label(),
            'notes' => $c->notes,
            'forages' => array_map(static fn (CoverForage $f): array => [
                'forage_id' => $f->forageId,
                'name' => $f->name,
                'life_cycle' => $f->lifeCycle?->value,
                'sown_on' => $f->sownOn,
            ], $c->forages),
        ];
    }
}
