<?php

declare(strict_types=1);

namespace App\Core\Entities;

use DateTimeImmutable;

/**
 * The WhatsApp conversation of one number: who writes, the active company and the message that
 * waits for the company to be chosen (plan v2, Part 02 §2).
 */
final class WhatsAppConversationEntity
{
    public function __construct(
        private readonly int $id,
        private readonly string $waId,
        private readonly int $userId,
        private readonly ?int $activeCompanyId,
        private readonly ?int $pendingMessageId,
        private readonly ?DateTimeImmutable $lastInboundAt,
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getWaId(): string
    {
        return $this->waId;
    }

    public function getUserId(): int
    {
        return $this->userId;
    }

    public function getActiveCompanyId(): ?int
    {
        return $this->activeCompanyId;
    }

    public function getPendingMessageId(): ?int
    {
        return $this->pendingMessageId;
    }

    public function getLastInboundAt(): ?DateTimeImmutable
    {
        return $this->lastInboundAt;
    }

    /**
     * A conversation starts anew after a silence longer than the window, or when no company was
     * ever chosen: the company has to be asked (or named) again.
     *
     * @param DateTimeImmutable|null $previousInboundAt the inbound before the current one
     */
    public function startsAnew(?DateTimeImmutable $previousInboundAt, DateTimeImmutable $now, int $idleHours): bool
    {
        if ($this->activeCompanyId === null || $previousInboundAt === null) {
            return true;
        }

        return $previousInboundAt < $now->modify("-{$idleHours} hours");
    }
}
