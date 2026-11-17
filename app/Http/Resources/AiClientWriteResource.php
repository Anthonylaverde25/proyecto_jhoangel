<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\ValueObjects\AiClientWriteRow;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property AiClientWriteRow $resource */
class AiClientWriteResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $row = $this->resource;

        return [
            'id' => $row->id,
            'operation_id' => $row->operationId,
            'channel' => ['code' => $row->channel->value, 'label' => $row->channel->label()],
            'action' => ['code' => $row->action->value, 'label' => $row->action->label()],
            'subject' => ['type' => $row->subjectType, 'id' => $row->subjectId, 'label' => $row->subjectLabel],
            'summary' => $row->summary,
            'details' => $row->details === [] ? null : $row->details,
            'user' => $row->userId !== null ? ['id' => $row->userId, 'name' => $row->userName] : null,
            'connection' => $row->connectionId !== null ? ['id' => $row->connectionId, 'name' => $row->connectionName] : null,
            'created_at' => $row->createdAt,
        ];
    }
}
