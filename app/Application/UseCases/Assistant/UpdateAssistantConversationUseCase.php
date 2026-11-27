<?php

declare(strict_types=1);

namespace App\Application\UseCases\Assistant;

use App\Core\Entities\AssistantConversation;
use App\Core\Interfaces\IAssistantConversationRepository;

/**
 * Updates a conversation's title and/or archive state, strictly scoped to (companyId, userId).
 */
final class UpdateAssistantConversationUseCase
{
    public function __construct(
        private readonly IAssistantConversationRepository $conversations,
    ) {
    }

    public function __invoke(
        string $uuid,
        int $companyId,
        int $userId,
        ?string $title = null,
        ?bool $archived = null,
    ): ?AssistantConversation {
        $existing = $this->conversations->findByUuidForUser($uuid, $companyId, $userId);
        if ($existing === null) {
            return null;
        }

        $normalizedTitle = $title !== null ? trim($title) : null;

        return $this->conversations->update($existing->getId(), $normalizedTitle, $archived);
    }
}
