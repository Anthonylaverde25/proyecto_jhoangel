<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Entities\BatchPaddockStayEntity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property-read BatchPaddockStayEntity $resource */
class PaddockStayResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $s = $this->resource;
        $until = $s->leftOn ?? now()->toDateString();

        return [
            'id' => $s->id,
            'batch_id' => $s->batchId,
            'batch_name' => $s->batchName,
            'paddock_id' => $s->paddockId,
            'paddock_name' => $s->paddockName,
            'entered_on' => $s->enteredOn,
            'left_on' => $s->leftOn,
            'days' => PaddockDays::between($s->enteredOn, $until),
            'is_current' => $s->isOpen(),
            'source' => $s->source->value,
            'source_label' => $s->source->label(),
            'exit_source' => $s->exitSource?->value,
            'exit_source_label' => $s->wentToPaddockName !== null ? "Pasó a {$s->wentToPaddockName}" : $s->exitSource?->label(),
        ];
    }
}
