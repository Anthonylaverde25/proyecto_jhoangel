<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\ValueObjects\PaddockBatch;
use App\Core\ValueObjects\PaddockMovePreview;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** What a move does (or did): from, to, with whom it shares, and the warnings. @property-read PaddockMovePreview $resource */
class PaddockMovePreviewResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $m = $this->resource;

        return [
            'batch' => ['id' => $m->batch->id, 'name' => $m->batch->name, 'heads' => $m->batch->heads],
            'date' => $m->date,
            'from' => $m->from === null ? null : [
                'paddock_id' => $m->from->paddockId,
                'paddock_name' => $m->from->paddockName,
                'entered_on' => $m->from->enteredOn,
                'days' => PaddockDays::between($m->from->enteredOn, $m->date),
            ],
            'to' => $m->to === null ? null : [
                'id' => $m->to->id,
                'name' => $m->to->name,
                'kind' => $m->to->kind->value,
            ],
            'shares_with' => array_map(fn (PaddockBatch $b) => ['id' => $b->id, 'name' => $b->name, 'heads' => $b->heads], $m->sharesWith),
            'warnings' => $m->warnings,
            // The order whose bulls are with the batch: the screen asks whether they go with it (P22).
            'service' => $m->service?->toArray(),
            // The running service the batch joins by entering there, and its planned orders that give way (H1/H4).
            'joins_service' => $m->joinsService,
            // Bulls an ended service left in the target paddock: a new order with this batch is proposed, never assumed.
            'lone_bulls' => $m->loneBulls,
        ];
    }
}
