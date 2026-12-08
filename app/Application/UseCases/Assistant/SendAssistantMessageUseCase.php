<?php

declare(strict_types=1);

namespace App\Application\UseCases\Assistant;

use App\Application\DTOs\Assistant\SendAssistantMessageDTO;
use App\Application\DTOs\Assistant\SendAssistantMessageResultDTO;
use App\Application\Services\Assistant\AssistantBlockSummarizer;
use App\Core\Entities\AssistantConversation;
use App\Core\Entities\AssistantMessage;
use App\Core\Exceptions\AssistantUnavailableException;
use App\Core\Exceptions\DomainException;
use App\Core\Interfaces\IAssistantConversationRepository;
use App\Core\Interfaces\IAssistantGateway;
use App\Core\Services\WhatsAppConfirmationReply;

/**
 * Executes one persisted conversational turn: validates ownership and active state, stores the
 * user's message, auto-titles on the first user message, replays the last 20 LLM turns to
 * ai-agent with conversation_id, and stores either the assistant reply or an error message.
 *
 * A confirmation card left by the previous reply is consumed by this message: the Confirmar button (sent as
 * "Confirmar") or a plain yes runs its stored write as is; anything else dismisses it. Cancelar or a plain no also
 * tells ai-agent, so the reply shows no new card; a change ("no, mandalo a Torada") may bring a corrected one. When
 * ai-agent reports that the confirmed write was refused, the card is stamped "failed".
 */
final class SendAssistantMessageUseCase
{
    private const LLM_HISTORY_LIMIT = 20;

    public function __construct(
        private readonly IAssistantConversationRepository $conversations,
        private readonly IAssistantGateway $assistant,
        private readonly AssistantBlockSummarizer $summarizer,
    ) {
    }

    /**
     * @throws DomainException when the conversation is archived
     */
    public function __invoke(SendAssistantMessageDTO $dto): ?SendAssistantMessageResultDTO
    {
        $conversation = $this->conversations->findByUuidForUser(
            $dto->conversationUuid,
            $dto->companyId,
            $dto->userId,
        );

        if ($conversation === null) {
            return null;
        }

        if ($conversation->isArchived()) {
            throw new DomainException('La conversación está archivada.');
        }

        $trimmed = trim($dto->message);
        $resolved = $this->conversations->takePendingConfirmation(
            $conversation->getId(),
            WhatsAppConfirmationReply::confirms('text', $trimmed),
        );
        $confirmedAction = $resolved !== null && $resolved['status'] === 'confirmed'
            ? ['actions' => $resolved['actions']]
            : null;
        $confirmationCancelled = $resolved !== null && $resolved['status'] === 'dismissed'
            && WhatsAppConfirmationReply::cancels($trimmed);
        $resolvedConfirmation = $resolved !== null
            ? ['message_id' => $resolved['message_id'], 'status' => $resolved['status']]
            : null;
        $isFirstUserMessage = $this->conversations->countUserMessages($conversation->getId()) === 0;

        $userMessage = $this->conversations->appendMessage(
            conversationId: $conversation->getId(),
            role: AssistantMessage::ROLE_USER,
            content: $trimmed,
        );

        if ($conversation->hasDefaultTitle() && $isFirstUserMessage) {
            $this->conversations->updateTitle(
                $conversation->getId(),
                AssistantConversation::deriveTitleFromPrompt($trimmed),
            );
        }

        $history = $this->conversations->recentHistoryForLlm(
            $conversation->getId(),
            self::LLM_HISTORY_LIMIT,
        );

        try {
            $answer = $this->assistant->ask(
                userToken: $dto->userToken,
                tenantHost: $dto->tenantHost,
                companyId: $dto->companyId,
                messages: $history,
                conversationId: $conversation->getUuid(),
                confirmedAction: $confirmedAction,
                confirmationCancelled: $confirmationCancelled,
            );
        } catch (AssistantUnavailableException $e) {
            $errorMessage = $this->conversations->appendMessage(
                conversationId: $conversation->getId(),
                role: AssistantMessage::ROLE_ERROR,
                content: $e->getMessage(),
            );

            $updated = $this->conversations->findByUuidForUser(
                $conversation->getUuid(),
                $dto->companyId,
                $dto->userId,
            ) ?? $conversation;

            return new SendAssistantMessageResultDTO(
                conversation: $updated,
                userMessage: $userMessage,
                errorMessage: $errorMessage,
                errorDetail: $e->getMessage(),
                resolvedConfirmation: $resolvedConfirmation,
            );
        }

        // The confirmed write ran but api-laravel refused it: the card says so instead of "Confirmado".
        if ($resolvedConfirmation !== null && $resolvedConfirmation['status'] === 'confirmed'
            && ($answer['confirmed_outcome'] ?? null) === 'failed') {
            $this->conversations->markConfirmationFailed($conversation->getId(), $resolvedConfirmation['message_id']);
            $resolvedConfirmation['status'] = 'failed';
        }

        $blocks = is_array($answer['blocks'] ?? null) ? array_values($answer['blocks']) : [];
        $toolsUsed = is_array($answer['tools_used'] ?? null)
            ? array_values(array_map('strval', array_filter($answer['tools_used'], 'is_scalar')))
            : [];
        $grounded = (bool) ($answer['grounded'] ?? false);
        $model = isset($answer['model']) && is_string($answer['model']) && $answer['model'] !== ''
            ? $answer['model']
            : null;

        $assistantMessage = $this->conversations->appendMessage(
            conversationId: $conversation->getId(),
            role: AssistantMessage::ROLE_ASSISTANT,
            content: $this->summarizer->summarize($blocks),
            blocks: $blocks,
            toolsUsed: $toolsUsed,
            grounded: $grounded,
            model: $model,
        );

        $updated = $this->conversations->findByUuidForUser(
            $conversation->getUuid(),
            $dto->companyId,
            $dto->userId,
        ) ?? $conversation;

        return new SendAssistantMessageResultDTO(
            conversation: $updated,
            userMessage: $userMessage,
            assistantMessage: $assistantMessage,
            resolvedConfirmation: $resolvedConfirmation,
        );
    }
}
