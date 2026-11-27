<?php

declare(strict_types=1);

namespace App\Application\DTOs\Assistant;

/**
 * Input required to persist and answer a new user message inside a web assistant conversation.
 */
final readonly class SendAssistantMessageDTO
{
    public function __construct(
        public string $conversationUuid,
        public string $message,
        public string $userToken,
        public string $tenantHost,
        public int $companyId,
        public int $userId,
    ) {
    }
}
