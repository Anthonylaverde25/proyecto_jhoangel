<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use DateTimeImmutable;

/** A stored message of a WhatsApp conversation, as the channel's use cases read it. */
final class WhatsAppMessageRecord
{
    public const DIRECTION_IN = 'in';
    public const DIRECTION_OUT = 'out';

    public const STATUS_RECEIVED = 'received';
    public const STATUS_PENDING_COMPANY = 'pending_company';
    public const STATUS_ANSWERED = 'answered';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SENT = 'sent';

    public function __construct(
        public readonly int $id,
        public readonly int $conversationId,
        public readonly string $direction,
        public readonly string $kind,
        public readonly ?string $body,
        public readonly string $status,
        public readonly ?string $choiceId,
        public readonly DateTimeImmutable $createdAt,
        public readonly ?string $wamid = null,
        public readonly ?int $companyId = null,
    ) {
    }
}
