<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\AssistantConversation;
use App\Core\Entities\AssistantMessage;

/**
 * Persistence contract for web assistant conversations and their messages.
 */
interface IAssistantConversationRepository
{
    /**
     * Lists conversations belonging to the given user in the given company, ordered by
     * COALESCE(last_message_at, created_at) DESC, id DESC.
     *
     * @return list<AssistantConversation>
     */
    public function listForUser(
        int $companyId,
        int $userId,
        bool $archived,
        int $limit,
        ?string $search = null,
    ): array;

    public function create(int $companyId, int $userId, string $title): AssistantConversation;

    /**
     * Finds a conversation strictly scoped to (companyId, userId). Returns null if missing or
     * owned by another user/company.
     */
    public function findByUuidForUser(
        string $uuid,
        int $companyId,
        int $userId,
        bool $withMessages = false,
    ): ?AssistantConversation;

    public function update(
        int $conversationId,
        ?string $title = null,
        ?bool $archived = null,
    ): AssistantConversation;

    public function deleteForUser(string $uuid, int $companyId, int $userId): bool;

    public function countUserMessages(int $conversationId): int;

    public function updateTitle(int $conversationId, string $title): void;

    /**
     * Appends a message to the conversation and optionally touches last_message_at.
     *
     * @param list<array<string, mixed>>|null $blocks
     * @param list<string>|null               $toolsUsed
     */
    public function appendMessage(
        int $conversationId,
        string $role,
        string $content,
        ?array $blocks = null,
        ?array $toolsUsed = null,
        bool $grounded = false,
        ?string $model = null,
        bool $touchLastMessageAt = true,
    ): AssistantMessage;

    /**
     * Loads up to $limit most recent LLM-relevant messages (role IN ('user', 'assistant'))
     * ordered chronologically (id ASC).
     *
     * @return list<array{role: string, content: string}>
     */
    public function recentHistoryForLlm(int $conversationId, int $limit = 20): array;

    /**
     * The write a drawer confirmation is waiting for: that of the conversation's last message, only if it is
     * the assistant's and carries an unresolved confirmation block. The block is marked confirmed or
     * dismissed in the same transaction (row locked), so it runs at most once and an old card never
     * records anything later.
     *
     * @return array{message_id: string, status: 'confirmed'|'dismissed', actions: list<array<string, mixed>>}|null
     *         The card resolved (message uuid, outcome and its stored writes), or null when there was none.
     */
    public function takePendingConfirmation(int $conversationId, bool $confirmed): ?array;

    /**
     * Marks a confirmed card as failed: the system ran its write and api-laravel refused it, so nothing (or not all
     * of it) was recorded. Only a card already stamped "confirmed" changes.
     */
    public function markConfirmationFailed(int $conversationId, string $messageUuid): void;
}
