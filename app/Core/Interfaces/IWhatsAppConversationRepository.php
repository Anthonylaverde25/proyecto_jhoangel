<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\WhatsAppConversationEntity;
use App\Core\ValueObjects\InboundWhatsAppMessage;
use App\Core\ValueObjects\WhatsAppMessageRecord;
use DateTimeImmutable;

/** Conversations, messages and per-company connections of the WhatsApp channel (tenant database). */
interface IWhatsAppConversationRepository
{
    public function findOrCreate(string $waId, int $userId, ?string $profileName): WhatsAppConversationEntity;

    public function find(int $conversationId): ?WhatsAppConversationEntity;

    /** @return int|null the new message id, or null when Meta already delivered this wamid */
    public function recordInbound(int $conversationId, InboundWhatsAppMessage $message): ?int;

    public function recordOutbound(int $conversationId, ?int $companyId, string $kind, string $body, ?string $wamid): void;

    public function findMessage(int $messageId): ?WhatsAppMessageRecord;

    /** The inbound before `$messageId`, to tell whether the conversation was idle. */
    public function previousInboundAt(int $conversationId, int $messageId): ?DateTimeImmutable;

    public function markMessage(
        int $messageId,
        string $status,
        ?int $companyId = null,
        ?string $error = null,
        ?array $toolsUsed = null,
        ?bool $grounded = null
    ): void;

    public function updateMessageBody(int $messageId, string $body): void;

    public function updateMessageTranscription(int $messageId, string $body, ?int $audioSeconds): void;

    public function updateOutboundStatus(string $wamid, string $status): void;

    public function setActiveCompany(int $conversationId, int $companyId): void;

    public function setPendingMessage(int $conversationId, ?int $messageId): void;

    public function touchInbound(int $conversationId, DateTimeImmutable $at): void;

    /**
     * Answered inbound and sent outbound messages of one company, oldest first.
     *
     * @return list<array{role: string, content: string}>
     */
    public function history(int $conversationId, int $companyId, DateTimeImmutable $since, int $limit, int $excludeMessageId): array;

    public function findCompanyConnectionId(int $conversationId, int $companyId): ?int;

    public function linkCompanyConnection(int $conversationId, int $companyId, int $mcpConnectionId): void;
}
