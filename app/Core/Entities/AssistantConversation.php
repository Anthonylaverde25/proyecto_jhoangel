<?php

declare(strict_types=1);

namespace App\Core\Entities;

use DateTimeImmutable;

/**
 * Pure domain entity representing a persisted web assistant conversation thread.
 */
final class AssistantConversation
{
    public const DEFAULT_TITLE = 'Nueva conversación';
    public const AUTO_TITLE_MAX_LENGTH = 80;

    /**
     * @param list<AssistantMessage>|null $messages Loaded messages in chronological order, or null when summary-only.
     */
    public function __construct(
        private readonly int $id,
        private readonly string $uuid,
        private readonly int $companyId,
        private readonly int $userId,
        private readonly string $title,
        private readonly ?DateTimeImmutable $lastMessageAt,
        private readonly ?DateTimeImmutable $archivedAt,
        private readonly DateTimeImmutable $createdAt,
        private readonly DateTimeImmutable $updatedAt,
        private readonly ?array $messages = null,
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

    public function getCompanyId(): int
    {
        return $this->companyId;
    }

    public function getUserId(): int
    {
        return $this->userId;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getLastMessageAt(): ?DateTimeImmutable
    {
        return $this->lastMessageAt;
    }

    public function getArchivedAt(): ?DateTimeImmutable
    {
        return $this->archivedAt;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** @return list<AssistantMessage>|null */
    public function getMessages(): ?array
    {
        return $this->messages;
    }

    public function isArchived(): bool
    {
        return $this->archivedAt !== null;
    }

    public function hasDefaultTitle(): bool
    {
        return $this->title === self::DEFAULT_TITLE;
    }

    /**
     * Builds an automatic conversation title from the first user prompt: collapses whitespace and
     * truncates to at most 80 characters plus an ellipsis when longer.
     */
    public static function deriveTitleFromPrompt(string $prompt): string
    {
        $collapsed = trim((string) preg_replace('/\s+/u', ' ', $prompt));

        if ($collapsed === '') {
            return self::DEFAULT_TITLE;
        }

        if (mb_strlen($collapsed, 'UTF-8') <= self::AUTO_TITLE_MAX_LENGTH) {
            return $collapsed;
        }

        return rtrim(mb_substr($collapsed, 0, self::AUTO_TITLE_MAX_LENGTH, 'UTF-8')) . '…';
    }
}
