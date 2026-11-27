<?php

declare(strict_types=1);

namespace App\Application\UseCases\Assistant;

use App\Core\Entities\AssistantConversation;
use App\Core\Interfaces\IAssistantConversationRepository;

/**
 * Creates a new empty web assistant conversation thread scoped to (companyId, userId).
 */
final class CreateAssistantConversationUseCase
{
    public function __construct(
        private readonly IAssistantConversationRepository $conversations,
    ) {
    }

    public function __invoke(int $companyId, int $userId, ?string $title = null): AssistantConversation
    {
        $normalizedTitle = $title !== null ? trim($title) : '';
        if ($normalizedTitle === '') {
            $normalizedTitle = AssistantConversation::DEFAULT_TITLE;
        }

        return $this->conversations->create($companyId, $userId, $normalizedTitle);
    }
}
