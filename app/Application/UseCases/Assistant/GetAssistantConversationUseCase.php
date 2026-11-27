<?php

declare(strict_types=1);

namespace App\Application\UseCases\Assistant;

use App\Core\Entities\AssistantConversation;
use App\Core\Interfaces\IAssistantConversationRepository;

/**
 * Loads a single conversation with all persisted messages in chronological order, strictly scoped
 * to (companyId, userId).
 */
final class GetAssistantConversationUseCase
{
    public function __construct(
        private readonly IAssistantConversationRepository $conversations,
    ) {
    }

    public function __invoke(string $uuid, int $companyId, int $userId): ?AssistantConversation
    {
        return $this->conversations->findByUuidForUser($uuid, $companyId, $userId, withMessages: true);
    }
}
