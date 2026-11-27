<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Entities\AssistantMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property AssistantMessage $resource
 */
final class AssistantMessageResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $message = $this->resource;

        return [
            'id' => $message->getUuid(),
            'role' => $message->getRole(),
            'content' => $message->getContent(),
            'blocks' => $message->getBlocks(),
            'tools_used' => $message->getToolsUsed(),
            'grounded' => $message->isGrounded(),
            'model' => $message->getModel(),
            'created_at' => $message->getCreatedAt()->format(DATE_ATOM),
        ];
    }
}
