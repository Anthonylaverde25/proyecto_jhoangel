<?php

declare(strict_types=1);

namespace App\Application\DTOs\Assistant;

use App\Core\Entities\AssistantConversation;
use App\Core\Entities\AssistantMessage;

/**
 * Result of executing one persisted turn against the assistant: always includes the updated
 * conversation summary and persisted user message, plus either the assistant reply or the
 * persisted error message when ai-agent was unavailable. `resolvedConfirmation` names the previous reply's
 * confirmation card this message consumed and how ({message_id, status}), so the drawer can show it.
 */
final readonly class SendAssistantMessageResultDTO
{
    public function __construct(
        public AssistantConversation $conversation,
        public AssistantMessage $userMessage,
        public ?AssistantMessage $assistantMessage = null,
        public ?AssistantMessage $errorMessage = null,
        public ?string $errorDetail = null,
        /** @var array{message_id: string, status: string}|null */
        public ?array $resolvedConfirmation = null,
    ) {
    }
}
