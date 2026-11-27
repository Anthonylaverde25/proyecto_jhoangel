<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Entities\AssistantConversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property AssistantConversation $resource
 */
final class AssistantConversationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $conversation = $this->resource;

        $payload = [
            'id' => $conversation->getUuid(),
            'title' => $conversation->getTitle(),
            'last_message_at' => $conversation->getLastMessageAt()?->format(DATE_ATOM),
            'archived_at' => $conversation->getArchivedAt()?->format(DATE_ATOM),
            'created_at' => $conversation->getCreatedAt()->format(DATE_ATOM),
            'updated_at' => $conversation->getUpdatedAt()->format(DATE_ATOM),
        ];

        if ($conversation->getMessages() !== null) {
            $payload['messages'] = AssistantMessageResource::collection($conversation->getMessages())->resolve($request);
        }

        return $payload;
    }
}
