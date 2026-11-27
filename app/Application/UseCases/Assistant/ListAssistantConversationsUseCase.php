<?php

declare(strict_types=1);

namespace App\Application\UseCases\Assistant;

use App\Core\Entities\AssistantConversation;
use App\Core\Interfaces\IAssistantConversationRepository;

/**
 * Lists the authenticated user's web assistant conversations within the active company.
 */
final class ListAssistantConversationsUseCase
{
    public function __construct(
        private readonly IAssistantConversationRepository $conversations,
    ) {
    }

    /** @return list<AssistantConversation> */
    public function __invoke(
        int $companyId,
        int $userId,
        bool $archived = false,
        int $limit = 50,
        ?string $search = null,
    ): array {
        return $this->conversations->listForUser($companyId, $userId, $archived, $limit, $search);
    }
}
