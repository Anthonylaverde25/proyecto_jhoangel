<?php

declare(strict_types=1);

namespace App\Application\UseCases\Assistant;

use App\Core\Interfaces\IAssistantConversationRepository;

/**
 * Permanently deletes a conversation (and cascading messages) owned by (companyId, userId).
 */
final class DeleteAssistantConversationUseCase
{
    public function __construct(
        private readonly IAssistantConversationRepository $conversations,
    ) {
    }

    public function __invoke(string $uuid, int $companyId, int $userId): bool
    {
        return $this->conversations->deleteForUser($uuid, $companyId, $userId);
    }
}
