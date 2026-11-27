<?php

declare(strict_types=1);

namespace App\Core\Entities;

use DateTimeImmutable;

/**
 * Pure domain entity representing a single message in a web assistant conversation.
 */
final class AssistantMessage
{
    public const ROLE_USER = 'user';
    public const ROLE_ASSISTANT = 'assistant';
    public const ROLE_ERROR = 'error';

    /**
     * @param list<array<string, mixed>>|null $blocks
     * @param list<string>|null               $toolsUsed
     */
    public function __construct(
        private readonly int $id,
        private readonly string $uuid,
        private readonly int $conversationId,
        private readonly string $role,
        private readonly string $content,
        private readonly ?array $blocks,
        private readonly ?array $toolsUsed,
        private readonly bool $grounded,
        private readonly ?string $model,
        private readonly DateTimeImmutable $createdAt,
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getUuid(): string
    {
        return $this->uuid;
    }

    public function getConversationId(): int
    {
        return $this->conversationId;
    }

    public function getRole(): string
    {
        return $this->role;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    /** @return list<array<string, mixed>>|null */
    public function getBlocks(): ?array
    {
        return $this->blocks;
    }

    /** @return list<string>|null */
    public function getToolsUsed(): ?array
    {
        return $this->toolsUsed;
    }

    public function isGrounded(): bool
    {
        return $this->grounded;
    }

    public function getModel(): ?string
    {
        return $this->model;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
